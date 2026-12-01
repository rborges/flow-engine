<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Docker;

/**
 * Python scripts started by a Dockerfile CMD/ENTRYPOINT or a compose service command/entrypoint.
 */
final class ContainerCommandScripts
{
    private const IGNORED_DIRECTORIES = [
        '.git', '.worktrees', '.claude', 'node_modules', 'vendor', '.venv', 'venv', '__pycache__',
    ];

    public function __construct(private readonly SimpleYamlParser $yaml = new SimpleYamlParser())
    {
    }

    /**
     * @return array<string, string[]> script path (relative ones prefixed with the file's directory)
     *         => files that start it
     */
    public function find(string $projectRoot): array
    {
        $root = rtrim(str_replace('\\', '/', realpath($projectRoot) ?: $projectRoot), '/');
        $scripts = [];

        foreach ($this->candidateFiles($root) as $file) {
            $name = strtolower(basename($file));
            $source = substr($file, strlen($root) + 1);
            $commands = str_starts_with($name, 'dockerfile') || str_ends_with($name, '.dockerfile')
                ? $this->dockerfileCommands($file)
                : $this->composeCommands($file);

            $directory = dirname($source);
            foreach ($commands as $label => $command) {
                foreach ($this->pythonScripts($command) as $script) {
                    // A relative path runs from the build context, taken here as the file's directory.
                    if (!str_starts_with($script, '/') && $directory !== '.') {
                        $script = $directory . '/' . (preg_replace('#^\./#', '', $script) ?? $script);
                    }
                    $scripts[$script][] = is_string($label) ? $source . '#' . $label : $source;
                }
            }
        }

        return array_map(static fn(array $sources): array => array_values(array_unique($sources)), $scripts);
    }

    /**
     * @return string[]
     */
    private function pythonScripts(string $command): array
    {
        $scripts = [];
        if (preg_match_all('#(?<![\w./-])([\w./-]+\.py)\b#', $command, $m)) {
            $scripts = $m[1];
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
     * @return string[]
     */
    private function dockerfileCommands(string $file): array
    {
        $content = @file_get_contents($file);
        if ($content === false) {
            return [];
        }

        $content = preg_replace('/\\\\\r?\n/', ' ', $content) ?? $content;
        preg_match_all('/^\s*(?:CMD|ENTRYPOINT)\s+(.+)$/mi', $content, $m);

        return $m[1];
    }

    /**
     * @return array<string, string> service name => command and entrypoint text
     */
    private function composeCommands(string $file): array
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
            if ($parts !== []) {
                $commands[(string) $name] = implode(' ', $parts);
            }
        }

        return $commands;
    }

    /**
     * @return string[]
     */
    private function candidateFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn(\SplFileInfo $current): bool => !$current->isDir()
                    || !in_array($current->getBasename(), self::IGNORED_DIRECTORIES, true)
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
