<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Docker;

use FlowEngine\Infrastructure\Analyzer\FilesystemProjectScanner;

/**
 * Python scripts started by a Dockerfile CMD/ENTRYPOINT or a compose service command/entrypoint.
 */
final class ContainerCommandScripts
{
    public function __construct(private readonly SimpleYamlParser $yaml = new SimpleYamlParser())
    {
    }

    /**
     * A relative script is listed from its build context first and then as written (from the
     * project root), since the real context of a Dockerfile is not known.
     *
     * @param string[] $excluded project-relative paths to skip (flow-engine.json `exclude`)
     * @return array<int, array{paths: string[], source: string}> candidate paths, preferred first
     */
    public function find(string $projectRoot, array $excluded = []): array
    {
        $root = rtrim(str_replace('\\', '/', realpath($projectRoot) ?: $projectRoot), '/');
        // Worktrees are other checkouts of the same project.
        $ignored = FilesystemProjectScanner::effectiveIgnoredPaths(array_merge(['.worktrees', '.claude'], $excluded));
        $found = [];

        foreach ($this->candidateFiles($root, $ignored) as $file) {
            $name = strtolower(basename($file));
            $source = substr($file, strlen($root) + 1);
            $commands = str_starts_with($name, 'dockerfile') || str_ends_with($name, '.dockerfile')
                ? $this->dockerfileCommands($file, dirname($source))
                : $this->composeCommands($file, dirname($source));

            foreach ($commands as $command) {
                $label = $command['service'] !== null ? $source . '#' . $command['service'] : $source;
                foreach ($this->pythonScripts($command['command']) as $script) {
                    $paths = str_starts_with($script, '/')
                        ? [$script]
                        : array_values(array_unique([
                            $this->normalize(ltrim($command['context'] . '/' . $script, '/')),
                            $script,
                        ]));
                    $found[] = ['paths' => $paths, 'source' => $label];
                }
            }
        }

        return $found;
    }

    /**
     * @return string[]
     */
    private function pythonScripts(string $command): array
    {
        $scripts = [];
        if (preg_match_all('#(?<![\w./-])([\w./-]+\.py)\b#', $command, $m)) {
            $scripts = array_map(fn(string $script): string => $this->normalize($script), $m[1]);
        }
        // `python -m pkg.worker` runs pkg/worker.py, or pkg/worker/__main__.py for a package.
        if (preg_match_all('/(?:^|[\s"\',\[])-m["\',\s]+([A-Za-z_][\w.]*)/', $command, $m)) {
            foreach ($m[1] as $module) {
                $path = str_replace('.', '/', $module);
                $scripts[] = $path . '.py';
                $scripts[] = $path . '/__main__.py';
            }
        }

        return array_values(array_unique($scripts));
    }

    /**
     * @return array<int, array{service: ?string, command: string, context: string}>
     */
    private function dockerfileCommands(string $file, string $directory): array
    {
        $content = @file_get_contents($file);
        if ($content === false) {
            return [];
        }

        $content = preg_replace('/\\\\\r?\n/', ' ', $content) ?? $content;
        preg_match_all('/^\s*(?:CMD|ENTRYPOINT)\s+(.+)$/mi', $content, $m);

        return array_map(
            static fn(string $command): array => ['service' => null, 'command' => $command, 'context' => $directory],
            $m[1]
        );
    }

    /**
     * @return array<int, array{service: ?string, command: string, context: string}>
     */
    private function composeCommands(string $file, string $directory): array
    {
        $services = $this->yaml->parseFile($file)['services'] ?? [];
        if (!is_array($services)) {
            return [];
        }

        $commands = [];
        foreach ($services as $name => $service) {
            if (!is_array($service)) {
                continue;
            }
            $parts = [];
            foreach (['entrypoint', 'command'] as $key) {
                $value = $service[$key] ?? null;
                if (is_string($value)) {
                    $parts[] = $value;
                } elseif (is_array($value)) {
                    $parts[] = implode(' ', array_filter($value, 'is_scalar'));
                }
            }
            if ($parts === []) {
                continue;
            }

            $build = $service['build'] ?? null;
            $context = is_array($build) ? ($build['context'] ?? null) : $build;
            $commands[] = [
                'service' => (string) $name,
                'command' => implode(' ', $parts),
                'context' => $this->normalize($directory . '/' . (is_string($context) ? $context : '.')),
            ];
        }

        return $commands;
    }

    /** Collapse `.` and `..` in a project-relative path; `/app/x.py` keeps its leading slash. */
    private function normalize(string $path): string
    {
        $absolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return ($absolute ? '/' : '') . implode('/', $parts);
    }

    /**
     * @param string[] $ignored
     * @return string[]
     */
    private function candidateFiles(string $root, array $ignored): array
    {
        if (!is_dir($root)) {
            return [];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn(\SplFileInfo $current): bool => !$current->isDir()
                    || !FilesystemProjectScanner::isPathIgnored(
                        substr(str_replace('\\', '/', $current->getPathname()), strlen($root) + 1),
                        $ignored
                    )
            ),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        $files = [];
        foreach ($iterator as $entry) {
            $name = strtolower($entry->getBasename());
            if ($entry->isFile() && (
                str_starts_with($name, 'dockerfile')
                || str_ends_with($name, '.dockerfile')
                || preg_match('/^(?:docker-)?compose(?:[.-][\w.-]+)?\.ya?ml$/', $name)
            )) {
                $files[] = str_replace('\\', '/', $entry->getPathname());
            }
        }
        sort($files);

        return $files;
    }
}
