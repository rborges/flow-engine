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
 */
final class DockerScriptEntrypoints
{
    /** Interpreter options that take a value: `-W error`, `-X dev`. */
    private const OPTIONS_WITH_VALUE = ['-W', '-X', '-Q', '--check-hash-based-pycs'];

    private const CONTROL_OPERATORS = ['&&', '||', ';', '|', '&'];

    private DockerTopologyAnalyzer $docker;

    private SimpleYamlParser $yaml;

    public function __construct(?DockerTopologyAnalyzer $docker = null, ?SimpleYamlParser $yaml = null)
    {
        $this->docker = $docker ?? new DockerTopologyAnalyzer();
        $this->yaml = $yaml ?? new SimpleYamlParser();
    }

    /**
     * @return string[] Sorted real paths of the project's Python files run by a container command
     */
    public function pythonFiles(string $projectRoot): array
    {
        $root = realpath($projectRoot) ?: $projectRoot;
        $discovered = $this->docker->discoverProjectFiles($root);
        $files = [];

        foreach ($discovered['dockerfiles'] as $dockerfile) {
            $command = $this->dockerfileCommand($dockerfile);
            $files = array_merge($files, $this->filesRunBy($command['tokens'], [dirname($dockerfile), $root], $command['workdir'], $root));
        }

        foreach ($discovered['composeFiles'] as $composeFile) {
            $parsed = $this->yaml->parseFile($composeFile);
            $services = is_array($parsed['services'] ?? null) ? $parsed['services'] : [];
            foreach ($services as $service) {
                if (is_array($service)) {
                    $files = array_merge($files, $this->composeServiceFiles($service, dirname($composeFile), $root));
                }
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * Stable identity of the set, for cache keys: changes when a command starts or stops running a file.
     *
     * @param string[] $files
     */
    public static function fingerprint(array $files): string
    {
        return $files === [] ? '' : hash('sha256', implode("\n", $files));
    }

    /**
     * @param array<string, mixed> $service
     * @return string[]
     */
    private function composeServiceFiles(array $service, string $composeDir, string $root): array
    {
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

        $workdir = is_string($service['working_dir'] ?? null) ? $service['working_dir'] : null;
        $workdir ??= is_file($dockerfile) ? $this->dockerfileCommand($dockerfile)['workdir'] : null;

        $tokens = array_merge($this->commandTokens($service['entrypoint'] ?? null), $this->commandTokens($service['command'] ?? null));

        return $this->filesRunBy($tokens, [$context, $composeDir, $root], $workdir, $root);
    }

    /**
     * Command and WORKDIR of the last build stage; the earlier stages do not run in the final image.
     *
     * @return array{tokens: string[], workdir: ?string}
     */
    private function dockerfileCommand(string $dockerfile): array
    {
        $content = @file_get_contents($dockerfile);
        if ($content === false) {
            return ['tokens' => [], 'workdir' => null];
        }

        $entrypoint = null;
        $cmd = null;
        $workdir = null;
        $joined = preg_replace('/\\\\[ \t]*\r?\n/', ' ', $content) ?? $content;

        foreach (preg_split('/\r?\n/', $joined) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !preg_match('/^([A-Za-z]+)\s+(.*)$/', $line, $m)) {
                continue;
            }

            switch (strtoupper($m[1])) {
                case 'FROM':
                    [$entrypoint, $cmd, $workdir] = [null, null, null];
                    break;
                case 'WORKDIR':
                    $workdir = trim($m[2], " \t\"'");
                    break;
                case 'ENTRYPOINT':
                    $entrypoint = $m[2];
                    break;
                case 'CMD':
                    $cmd = $m[2];
                    break;
            }
        }

        $entrypointTokens = $entrypoint !== null ? $this->commandTokens($entrypoint) : [];
        // Exec-form ENTRYPOINT receives CMD as arguments; a shell-form one ignores it.
        $entrypointIsExec = $entrypoint !== null && str_starts_with(ltrim($entrypoint), '[');
        $cmdTokens = $cmd !== null && ($entrypoint === null || $entrypointIsExec) ? $this->commandTokens($cmd) : [];

        return ['tokens' => array_merge($entrypointTokens, $cmdTokens), 'workdir' => $workdir];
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
     * @param string[] $baseDirs
     * @return string[]
     */
    private function filesRunBy(array $tokens, array $baseDirs, ?string $workdir, string $root): array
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
                    $file = isset($tokens[$j + 1]) ? $this->resolveModule($tokens[$j + 1], $baseDirs, $root) : null;
                    break;
                }
                if (in_array($token, self::OPTIONS_WITH_VALUE, true)) {
                    $j++;
                    continue;
                }
                if (str_starts_with($token, '-')) {
                    continue;
                }

                $file = $this->resolveFile($token, $baseDirs, $workdir, $root);
                break;
            }

            if ($file !== null) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * @param string[] $baseDirs
     */
    private function resolveModule(string $module, array $baseDirs, string $root): ?string
    {
        $path = str_replace('.', '/', $module);
        foreach ([$path . '.py', $path . '/__main__.py'] as $relative) {
            $file = $this->firstExisting([$relative], $baseDirs, $root);
            if ($file !== null) {
                return $file;
            }
        }

        return null;
    }

    /**
     * A script path as the container sees it (`/app/worker.py`, `worker.py`, `./jobs/run.py`) mapped
     * to a file of the project: relative to the WORKDIR, to the build context, or with the leading
     * directories of an absolute path dropped until it matches (`COPY . /srv/app`).
     *
     * @param string[] $baseDirs
     */
    private function resolveFile(string $script, array $baseDirs, ?string $workdir, string $root): ?string
    {
        if (!str_ends_with($script, '.py')) {
            return null;
        }

        $candidates = [];
        if (str_starts_with($script, '/')) {
            $prefix = $workdir !== null ? rtrim($workdir, '/') . '/' : null;
            if ($prefix !== null && str_starts_with($script, $prefix)) {
                $candidates[] = substr($script, strlen($prefix));
            }
            $segments = explode('/', ltrim($script, '/'));
            for ($i = 0; $i < count($segments); $i++) {
                $candidates[] = implode('/', array_slice($segments, $i));
            }
        } else {
            $candidates[] = preg_replace('#^(?:\./)+#', '', $script) ?? $script;
        }

        return $this->firstExisting($candidates, $baseDirs, $root);
    }

    /**
     * @param string[] $relatives
     * @param string[] $baseDirs
     */
    private function firstExisting(array $relatives, array $baseDirs, string $root): ?string
    {
        foreach ($relatives as $relative) {
            foreach ($baseDirs as $base) {
                $real = realpath($base . DIRECTORY_SEPARATOR . $relative);
                if ($real !== false && is_file($real) && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                    return $real;
                }
            }
        }

        return null;
    }

    private function join(string $baseDir, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $baseDir . DIRECTORY_SEPARATOR . $path;
    }
}
