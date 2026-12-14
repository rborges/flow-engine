<?php

namespace FlowEngine\Domain\Project;

/**
 * Source roots a project declares in `composer.json` (`autoload.psr-4` and `autoload.classmap`).
 *
 * Paths are relative to the project root, without `./` or a trailing slash (`.` for the root
 * itself), only directories that exist, never inside `vendor`. `autoload-dev` is not read:
 * test code is excluded from the scan by default.
 */
final class ComposerAutoloadRoots
{
    /**
     * psr-4 roots in declaration order.
     *
     * @return array<string, string> relative directory => first namespace declared for it
     */
    public function psr4Roots(string $projectRoot): array
    {
        $roots = [];
        foreach ($this->autoload($projectRoot)['psr-4'] ?? [] as $namespace => $paths) {
            foreach ((array) $paths as $path) {
                $relative = $this->existingDirectory($projectRoot, $path);
                if ($relative !== null) {
                    $roots[$relative] ??= (string) $namespace;
                }
            }
        }

        return $roots;
    }

    /**
     * psr-4 roots followed by classmap directories, without repetition.
     *
     * @return string[]
     */
    public function roots(string $projectRoot): array
    {
        $roots = array_keys($this->psr4Roots($projectRoot));
        foreach ((array) ($this->autoload($projectRoot)['classmap'] ?? []) as $path) {
            $relative = $this->existingDirectory($projectRoot, $path);
            if ($relative !== null) {
                $roots[] = $relative;
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * @return array<string, mixed>
     */
    private function autoload(string $projectRoot): array
    {
        $file = rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . 'composer.json';
        if (!is_file($file)) {
            return [];
        }

        $decoded = json_decode((string) @file_get_contents($file), true);
        $autoload = is_array($decoded) ? ($decoded['autoload'] ?? []) : [];

        return is_array($autoload) ? $autoload : [];
    }

    private function existingDirectory(string $projectRoot, mixed $path): ?string
    {
        if (!is_string($path)) {
            return null;
        }

        $relative = trim(str_replace('\\', '/', $path));
        while (str_starts_with($relative, './')) {
            $relative = substr($relative, 2);
        }
        $relative = trim($relative, '/');
        $relative = $relative === '' ? '.' : $relative;

        if ($relative === 'vendor' || str_starts_with($relative, 'vendor/') || str_contains($relative, '..')) {
            return null;
        }

        $absolute = $relative === '.' ? $projectRoot : rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . $relative;

        return is_dir($absolute) ? $this->onDiskSpelling($projectRoot, $relative) : null;
    }

    /**
     * Spelling of the folders as they are on disk: on a case-insensitive file system `App/` finds
     * `app/`, and the scan include and the warnings have to name the folder that exists.
     */
    private function onDiskSpelling(string $projectRoot, string $relative): string
    {
        if ($relative === '.') {
            return $relative;
        }

        $current = rtrim($projectRoot, '/\\');
        $segments = [];
        foreach (explode('/', $relative) as $segment) {
            $entries = @scandir($current) ?: [];
            if (!in_array($segment, $entries, true)) {
                foreach ($entries as $entry) {
                    if (strcasecmp($entry, $segment) === 0) {
                        $segment = $entry;
                        break;
                    }
                }
            }
            $segments[] = $segment;
            $current .= DIRECTORY_SEPARATOR . $segment;
        }

        return implode('/', $segments);
    }
}
