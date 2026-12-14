<?php

namespace FlowEngine\Infrastructure\Docker;

/**
 * Python modules that a Dockerfile or a compose service runs as the container command.
 *
 * `CMD ["python", "worker.py"]`, `ENTRYPOINT python -m pkg.worker`, a compose `command:` or
 * `entrypoint:` name a file whose top-level code is the program: that file is a script entrypoint
 * even without an `if __name__ == "__main__"` guard. Best-effort: only commands that invoke a
 * Python interpreter on a file or module of the project are read; anything else (a shell
 * script, `uvicorn app:main`, a YAML block scalar) is ignored, and so is an unreadable file.
 *
 * A relative script path or `python -m module` runs from the WORKDIR of the final stage (the compose
 * `working_dir` when present). That container path is mapped back to the project through what
 * puts files in the image: the `COPY`/`ADD` instructions (`COPY . /app` + `WORKDIR /app/jobs` is
 * `jobs/`) and the compose bind mounts. With a WORKDIR the project root is never a fallback base;
 * when the path cannot be mapped (a `COPY --from` of another stage, an `ADD` of a URL, nothing
 * copying it) nothing is marked and a warning says why. Without a WORKDIR the build context and the
 * project root are tried, as before.
 */
final class DockerScriptEntrypoints
{
    /** Interpreter options that take a value: `-W error`, `-X dev`. */
    private const OPTIONS_WITH_VALUE = ['-W', '-X', '-Q', '--check-hash-based-pycs'];

    private const CONTROL_OPERATORS = ['&&', '||', ';', '|', '&'];

    private DockerTopologyAnalyzer $docker;

    private SimpleYamlParser $yaml;

    /** @var string[] */
    private array $warnings = [];

    /** @var array<string, string[]> real path => Dockerfiles and compose services whose command runs it */
    private array $startedBy = [];

    public function __construct(?DockerTopologyAnalyzer $docker = null, ?SimpleYamlParser $yaml = null)
    {
        $this->docker = $docker ?? new DockerTopologyAnalyzer();
        $this->yaml = $yaml ?? new SimpleYamlParser();
    }

    /**
     * @param string[] $excludedPaths `scan.exclude` entries: Dockerfiles and compose files under them are not read
     * @return string[] Sorted real paths of the project's Python files run by a container command
     */
    public function pythonFiles(string $projectRoot, array $excludedPaths = []): array
    {
        $this->warnings = [];
        $this->startedBy = [];
        $root = realpath($projectRoot) ?: $projectRoot;
        $discovered = $this->docker->discoverProjectFiles($root, $excludedPaths);
        $files = [];

        foreach ($discovered['dockerfiles'] as $dockerfile) {
            $command = $this->dockerfileCommand($dockerfile);
            $files = array_merge($files, $this->filesRunBy($command['tokens'], [
                'baseDirs' => [dirname($dockerfile), $root],
                'workdir' => $command['workdir'],
                'copies' => $command['copies'],
                'contexts' => [dirname($dockerfile), $root],
                'mounts' => [],
                'origin' => $this->relative($dockerfile, $root),
            ], $root));
        }

        foreach ($discovered['composeFiles'] as $composeFile) {
            $parsed = $this->yaml->parseFile($composeFile);
            $services = is_array($parsed['services'] ?? null) ? $parsed['services'] : [];
            foreach ($services as $name => $service) {
                if (is_array($service)) {
                    $files = array_merge($files, $this->composeServiceFiles((string) $name, $service, $composeFile, $root));
                }
            }
        }

        $files = array_values(array_unique($files));
        sort($files);
        $this->warnings = array_values(array_unique($this->warnings));

        return $files;
    }

    /**
     * Commands of the last pythonFiles() call that name a file the analysis could not place in the
     * project: not marked as entrypoints, and said so instead of dropped silently.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * What runs each file of the last pythonFiles() call: the Dockerfile (`docker/Dockerfile`) or the
     * compose service (`docker-compose.yml (service worker)`), relative to the project root.
     *
     * @return array<string, string[]> real path => sorted origins
     */
    public function startedBy(): array
    {
        $startedBy = [];
        foreach ($this->startedBy as $file => $origins) {
            $origins = array_values(array_unique(array_map(static fn(string $origin): string => str_replace('\\', '/', $origin), $origins)));
            sort($origins);
            $startedBy[$file] = $origins;
        }
        ksort($startedBy);

        return $startedBy;
    }

    /**
     * Stable identity of the set, for cache keys: changes when a command starts or stops running a
     * file, or when another Dockerfile or service runs it.
     *
     * @param string[] $files
     * @param array<string, string[]> $startedBy startedBy() of the same call
     */
    public static function fingerprint(array $files, array $startedBy = []): string
    {
        if ($files === []) {
            return '';
        }

        $lines = array_map(static fn(string $file): string => $file . "\t" . implode(',', $startedBy[$file] ?? []), $files);

        return hash('sha256', implode("\n", $lines));
    }

    /**
     * @param array<string, mixed> $service
     * @return string[]
     */
    private function composeServiceFiles(string $name, array $service, string $composeFile, string $root): array
    {
        $composeDir = dirname($composeFile);
        $context = $composeDir;
        $dockerfile = null;
        $build = $service['build'] ?? null;
        if (is_string($build)) {
            $context = $this->join($composeDir, $build);
        } elseif (is_array($build)) {
            $context = $this->join($composeDir, is_string($build['context'] ?? null) ? $build['context'] : '.');
            if (is_string($build['dockerfile'] ?? null)) {
                $dockerfile = $this->join($context, $build['dockerfile']);
            }
        }
        $dockerfile ??= $context . DIRECTORY_SEPARATOR . 'Dockerfile';

        $command = is_file($dockerfile) ? $this->dockerfileCommand($dockerfile) : ['tokens' => [], 'workdir' => null, 'copies' => []];
        $workdir = is_string($service['working_dir'] ?? null) ? $service['working_dir'] : $command['workdir'];

        $tokens = array_merge($this->commandTokens($service['entrypoint'] ?? null), $this->commandTokens($service['command'] ?? null));

        return $this->filesRunBy($tokens, [
            'baseDirs' => [$context, $composeDir, $root],
            'workdir' => $workdir,
            'copies' => $command['copies'],
            'contexts' => [$context],
            'mounts' => $this->composeMounts($service['volumes'] ?? null, $composeDir),
            'origin' => sprintf('%s (service %s)', $this->relative($composeFile, $root), $name),
        ], $root);
    }

    /**
     * Bind mounts of a compose service: host path (absolute) and the container path it appears at.
     *
     * @return array<int, array{host: string, container: string}>
     */
    private function composeMounts(mixed $volumes, string $composeDir): array
    {
        if (!is_array($volumes)) {
            return [];
        }

        $mounts = [];
        foreach ($volumes as $volume) {
            $host = $container = null;
            if (is_string($volume)) {
                $parts = explode(':', $volume);
                if (count($parts) >= 2) {
                    [$host, $container] = $parts;
                }
            } elseif (is_array($volume)) {
                $host = is_string($volume['source'] ?? null) ? $volume['source'] : null;
                $container = is_string($volume['target'] ?? null) ? $volume['target'] : null;
            }
            // `./src:/app` binds a path of the project; `data:/app` names a volume.
            if ($host === null || $container === null || $host === '' || !preg_match('#^(?:\.{1,2}(?:/|$)|/)#', $host)) {
                continue;
            }
            $mounts[] = ['host' => $this->hostPath($this->join($composeDir, $host)), 'container' => $this->normalizeContainerPath($container, null)];
        }

        return $mounts;
    }

    /**
     * Command, WORKDIR and COPY/ADD of the last build stage. The earlier stages do not run in the final
     * image, except a stage the final one starts `FROM` (it inherits its files, WORKDIR and command).
     *
     * @return array{tokens: string[], workdir: ?string, copies: list<array{sources: string[], dest: string, external: ?string}>}
     */
    private function dockerfileCommand(string $dockerfile): array
    {
        $content = @file_get_contents($dockerfile);
        if ($content === false) {
            return ['tokens' => [], 'workdir' => null, 'copies' => []];
        }

        $blank = ['entrypoint' => null, 'cmd' => null, 'workdir' => null, 'copies' => []];
        $state = $blank;
        $stages = [];
        $alias = null;
        $joined = preg_replace('/\\\\[ \t]*\r?\n/', ' ', $content) ?? $content;

        foreach (preg_split('/\r?\n/', $joined) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !preg_match('/^([A-Za-z]+)\s+(.*)$/', $line, $m)) {
                continue;
            }

            switch (strtoupper($m[1])) {
                case 'FROM':
                    if ($alias !== null) {
                        $stages[$alias] = $state;
                    }
                    $words = preg_split('/\s+/', trim(preg_replace('/--\S+/', '', $m[2]) ?? $m[2])) ?: [];
                    $state = $stages[$words[0] ?? ''] ?? $blank;
                    $alias = isset($words[1]) && strtoupper($words[1]) === 'AS' && isset($words[2]) ? $words[2] : null;
                    break;
                case 'WORKDIR':
                    $state['workdir'] = $this->normalizeContainerPath(trim($m[2], " \t\"'"), $state['workdir']);
                    break;
                case 'ENTRYPOINT':
                    $state['entrypoint'] = $m[2];
                    break;
                case 'CMD':
                    $state['cmd'] = $m[2];
                    break;
                case 'COPY':
                case 'ADD':
                    $copy = $this->copyInstruction($m[2], strtoupper($m[1]) === 'ADD', $state['workdir']);
                    if ($copy !== null) {
                        $state['copies'][] = $copy;
                    }
                    break;
            }
        }

        $entrypoint = $state['entrypoint'];
        $cmd = $state['cmd'];
        $entrypointTokens = $entrypoint !== null ? $this->commandTokens($entrypoint) : [];
        // Exec-form ENTRYPOINT receives CMD as arguments; a shell-form one ignores it.
        $entrypointIsExec = $entrypoint !== null && str_starts_with(ltrim($entrypoint), '[');
        $cmdTokens = $cmd !== null && ($entrypoint === null || $entrypointIsExec) ? $this->commandTokens($cmd) : [];

        return ['tokens' => array_merge($entrypointTokens, $cmdTokens), 'workdir' => $state['workdir'], 'copies' => $state['copies']];
    }

    /**
     * One COPY/ADD: the sources (relative to the build context) and the absolute destination in the
     * image. `external` says why the sources are not files of the project (another stage, a URL...).
     *
     * @return array{sources: string[], dest: string, external: ?string}|null
     */
    private function copyInstruction(string $arguments, bool $isAdd, ?string $workdir): ?array
    {
        $external = null;
        $arguments = trim($arguments);
        if ($arguments !== '' && $arguments[0] === '[') {
            $words = $this->commandTokens($arguments);
        } else {
            $words = [];
            foreach ($this->shellWords($arguments) as $word) {
                if (str_starts_with($word, '--')) {
                    if (preg_match('/^--from=(.+)$/i', $word, $from) === 1) {
                        $external = sprintf('COPY --from=%s (another stage or image)', $from[1]);
                    }
                    continue;
                }
                $words[] = $word;
            }
        }

        if (count($words) < 2) {
            return null;
        }

        $dest = array_pop($words);
        foreach ($words as $source) {
            if (preg_match('#^(?:https?|git)://|^git@#i', $source) === 1) {
                $external ??= 'ADD of a URL';
            } elseif (str_starts_with($source, '<<')) {
                $external ??= 'a heredoc source';
            } elseif ($isAdd && preg_match('/\.(?:tar|tgz|tar\.\w+)$/i', $source) === 1) {
                $external ??= 'ADD of an archive (extracted into the image)';
            }
        }

        $absolute = $this->normalizeContainerPath($dest, $workdir);
        // A file source lands inside the destination when it is a directory: a trailing slash, `.`/`..`,
        // or the WORKDIR in force (the WORKDIR instruction creates it, so it already is one).
        $destIsDirectory = str_ends_with($dest, '/')
            || in_array($dest, ['.', '..'], true)
            || str_ends_with($dest, '/.')
            || str_ends_with($dest, '/..')
            || ($workdir !== null && $absolute === $workdir);

        return [
            'sources' => $words,
            'dest' => $destIsDirectory && $absolute !== '/' ? $absolute . '/' : $absolute,
            'external' => $external,
        ];
    }

    /**
     * @return string[] words of a command given as a JSON array, a YAML list or a shell string
     */
    private function commandTokens(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(
                static fn($item): string => is_scalar($item) ? (string) $item : '',
                $value
            ), static fn(string $word): bool => $word !== ''));
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        $value = trim($value);
        if ($value[0] === '[') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $this->commandTokens($decoded);
            }
        }

        return $this->shellWords($value);
    }

    /**
     * Words of a shell line, expanding what follows `-c` (`sh -c "python worker.py"`) in place.
     *
     * @return string[]
     */
    private function shellWords(string $line): array
    {
        preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $line, $matches, PREG_SET_ORDER);

        $words = [];
        foreach ($matches as $match) {
            $word = ($match[3] ?? '') !== '' ? $match[3] : (($match[2] ?? '') !== '' ? $match[2] : ($match[1] ?? ''));
            $previous = $words === [] ? '' : $words[count($words) - 1];
            if (preg_match('/^-[a-z]*c$/', $previous) === 1 && str_contains($word, ' ')) {
                array_push($words, ...$this->shellWords($word));
                continue;
            }
            $words[] = $word;
        }

        return $words;
    }

    /**
     * @param string[] $tokens
     * @param array{baseDirs: string[], workdir: ?string, copies: list<array{sources: string[], dest: string, external: ?string}>, contexts: string[], mounts: array<int, array{host: string, container: string}>, origin: string} $env
     * @return string[]
     */
    private function filesRunBy(array $tokens, array $env, string $root): array
    {
        $files = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (preg_match('/^(?:python|pypy)[0-9.]*$/', basename($tokens[$i])) !== 1) {
                continue;
            }

            $file = null;
            for ($j = $i + 1; $j < $count && !in_array($tokens[$j], self::CONTROL_OPERATORS, true); $j++) {
                $token = $tokens[$j];
                if ($token === '-c') {
                    break;
                }
                if (preg_match('/^-[A-Za-z]*m$/', $token) === 1) {
                    $file = isset($tokens[$j + 1]) ? $this->resolveModule($tokens[$j + 1], $env, $root) : null;
                    break;
                }
                if (in_array($token, self::OPTIONS_WITH_VALUE, true)) {
                    $j++;
                    continue;
                }
                if (str_starts_with($token, '-')) {
                    continue;
                }

                $file = $this->resolveFile($token, $env, $root);
                break;
            }

            if ($file !== null) {
                $files[] = $file;
                $this->startedBy[$file][] = $env['origin'];
            }
        }

        return $files;
    }

    /**
     * @param array{baseDirs: string[], workdir: ?string, copies: list<array{sources: string[], dest: string, external: ?string}>, contexts: string[], mounts: array<int, array{host: string, container: string}>, origin: string} $env
     */
    private function resolveModule(string $module, array $env, string $root): ?string
    {
        $path = str_replace('.', '/', $module);
        $relatives = [$path . '.py', $path . '/__main__.py'];

        if ($env['workdir'] !== null) {
            return $this->resolveUnderWorkdir($relatives, '-m ' . $module, $env, $root);
        }

        foreach ($relatives as $relative) {
            $file = $this->firstExisting([$relative], $env['baseDirs'], $root);
            if ($file !== null) {
                return $file;
            }
        }

        return null;
    }

    /**
     * A script path as the container sees it (`/app/worker.py`, `worker.py`, `./jobs/run.py`) mapped
     * to a file of the project.
     *
     * Relative to a WORKDIR, the container path is mapped through COPY/ADD and the mounts, and only
     * that. An absolute one is tried the same way first, then with the leading directories dropped
     * until it matches (`COPY . /srv/app`). Without a WORKDIR a relative path is looked up in the build
     * context and the project root.
     *
     * @param array{baseDirs: string[], workdir: ?string, copies: list<array{sources: string[], dest: string, external: ?string}>, contexts: string[], mounts: array<int, array{host: string, container: string}>, origin: string} $env
     */
    private function resolveFile(string $script, array $env, string $root): ?string
    {
        if (!str_ends_with($script, '.py')) {
            return null;
        }

        if (!str_starts_with($script, '/')) {
            $relative = preg_replace('#^(?:\./)+#', '', $script) ?? $script;

            return $env['workdir'] !== null
                ? $this->resolveUnderWorkdir([$relative], $script, $env, $root)
                : $this->firstExisting([$relative], $env['baseDirs'], $root);
        }

        $mapped = $this->mapContainerPath($this->normalizeContainerPath($script, null), $env, $root, $unused);
        if ($mapped !== null) {
            return $mapped;
        }

        $candidates = [];
        $workdir = $env['workdir'];
        $prefix = $workdir !== null ? rtrim($workdir, '/') . '/' : null;
        if ($prefix !== null && str_starts_with($script, $prefix)) {
            $candidates[] = substr($script, strlen($prefix));
        }
        $segments = explode('/', ltrim($script, '/'));
        for ($i = 0; $i < count($segments); $i++) {
            $candidates[] = implode('/', array_slice($segments, $i));
        }

        return $this->firstExisting($candidates, $env['baseDirs'], $root);
    }

    /**
     * Place paths relative to the WORKDIR (the alternatives are tried in order) in the project, or
     * warn why not.
     *
     * @param string[] $relatives
     * @param array{baseDirs: string[], workdir: ?string, copies: list<array{sources: string[], dest: string, external: ?string}>, contexts: string[], mounts: array<int, array{host: string, container: string}>, origin: string} $env
     */
    private function resolveUnderWorkdir(array $relatives, string $shown, array $env, string $root): ?string
    {
        $workdir = (string) $env['workdir'];
        if (str_contains($workdir, '$')) {
            $this->warnings[] = sprintf(
                'Docker: %s runs `python %s` from WORKDIR %s, which uses a variable the analysis cannot expand; not marked as a script entrypoint.',
                $env['origin'],
                $shown,
                $workdir
            );

            return null;
        }

        $reason = null;
        foreach ($relatives as $relative) {
            $file = $this->mapContainerPath($this->normalizeContainerPath($relative, $workdir), $env, $root, $reason);
            if ($file !== null) {
                return $file;
            }
        }

        $this->warnings[] = sprintf(
            'Docker: %s runs `python %s` from WORKDIR %s, but that path cannot be mapped to a project file (%s); not marked as a script entrypoint.',
            $env['origin'],
            $shown,
            $workdir,
            $reason ?? 'no COPY/ADD or mount puts it in the container'
        );

        return null;
    }

    /**
     * The project file that appears at `$containerPath` in the container: through a bind mount, else
     * through the COPY/ADD instructions (the last one wins, as in the image).
     *
     * @param array{baseDirs: string[], workdir: ?string, copies: list<array{sources: string[], dest: string, external: ?string}>, contexts: string[], mounts: array<int, array{host: string, container: string}>, origin: string} $env
     * @param-out ?string $reason
     */
    private function mapContainerPath(string $containerPath, array $env, string $root, ?string &$reason): ?string
    {
        $reason = null;

        foreach ($env['mounts'] as $mount) {
            $rest = $this->under($containerPath, $mount['container']);
            if ($rest !== null) {
                $file = $this->projectFile($mount['host'] . ($rest === '' ? '' : '/' . $rest), $root);
                if ($file !== null) {
                    return $file;
                }
                $reason = sprintf('the mount of %s has no such file', $this->relative($mount['host'], $root));
            }
        }

        foreach (array_reverse($env['copies']) as $copy) {
            $dest = rtrim($copy['dest'], '/') === '' ? '/' : rtrim($copy['dest'], '/');
            $destIsDirectory = str_ends_with($copy['dest'], '/') || count($copy['sources']) > 1;
            foreach ($copy['sources'] as $source) {
                $source = trim((string) preg_replace('#^(?:\./)+#', '', $source), '/');
                foreach ($this->copySourcePaths($source, $env['contexts']) as [$sourcePath, $sourceName]) {
                    $candidate = null;
                    if (is_dir($sourcePath)) {
                        $rest = $this->under($containerPath, $dest);
                        $candidate = $rest === null ? null : $sourcePath . ($rest === '' ? '' : '/' . $rest);
                    } else {
                        $target = $destIsDirectory ? rtrim($dest, '/') . '/' . basename($sourceName) : $dest;
                        $candidate = $containerPath === $target ? $sourcePath : null;
                    }

                    if ($candidate === null) {
                        if ($copy['external'] !== null && $this->under($containerPath, $dest) !== null) {
                            $reason = sprintf('covered by %s', $copy['external']);
                        }
                        continue;
                    }

                    $file = $this->projectFile($candidate, $root);
                    if ($file !== null) {
                        return $file;
                    }
                    $reason ??= sprintf('COPY %s -> %s has no such file in the project', $source === '' ? '.' : $source, $copy['dest']);
                }
            }
        }

        return null;
    }

    /**
     * The build-context paths a COPY/ADD source names: the path itself, or what a glob (`*`, `?`, `[`)
     * matches in each context. Yields [absolute path, source name relative to the context].
     *
     * @param string[] $contexts
     * @return list<array{0: string, 1: string}>
     */
    private function copySourcePaths(string $source, array $contexts): array
    {
        $paths = [];
        foreach ($contexts as $context) {
            if (preg_match('/[*?\[]/', $source) !== 1) {
                $paths[] = [$source === '' || $source === '.' ? $context : $context . '/' . $source, $source];
                continue;
            }
            foreach (glob($context . '/' . $source) ?: [] as $match) {
                $paths[] = [$match, substr($match, strlen($context) + 1)];
            }
        }

        return $paths;
    }

    /**
     * What follows `$directory` in `$path`: '' when they are the same, null when `$path` is elsewhere.
     */
    private function under(string $path, string $directory): ?string
    {
        $directory = rtrim($directory, '/');
        if ($path === $directory) {
            return '';
        }

        return str_starts_with($path, $directory . '/') ? substr($path, strlen($directory) + 1) : null;
    }

    private function projectFile(string $path, string $root): ?string
    {
        $real = realpath($path);

        return $real !== false && is_file($real) && str_starts_with($real, $root . DIRECTORY_SEPARATOR) ? $real : null;
    }

    /**
     * @param string[] $relatives
     * @param string[] $baseDirs
     */
    private function firstExisting(array $relatives, array $baseDirs, string $root): ?string
    {
        foreach ($relatives as $relative) {
            foreach ($baseDirs as $base) {
                $file = $this->projectFile($base . DIRECTORY_SEPARATOR . $relative, $root);
                if ($file !== null) {
                    return $file;
                }
            }
        }

        return null;
    }

    /**
     * An absolute container path from `$path`, relative to `$workdir` when it is not absolute, with `.`
     * and `..` resolved.
     */
    private function normalizeContainerPath(string $path, ?string $workdir): string
    {
        if (str_contains($path, '$')) {
            return $path; // ARG/ENV reference: only the build knows the value
        }

        $full = str_starts_with($path, '/') ? $path : rtrim($workdir ?? '/', '/') . '/' . $path;

        return $this->normalizePath($full);
    }

    private function normalizePath(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return '/' . implode('/', $parts);
    }

    /** Host directory resolved like the root; normalizePath() is POSIX-only and would yield `/C:\x` on Windows. */
    private function hostPath(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }

        return DIRECTORY_SEPARATOR === '/' ? $this->normalizePath($path) : $path;
    }

    private function relative(string $path, string $root): string
    {
        return str_starts_with($path, $root . DIRECTORY_SEPARATOR) ? substr($path, strlen($root) + 1) : $path;
    }

    private function join(string $baseDir, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $baseDir . DIRECTORY_SEPARATOR . $path;
    }
}
