<?php

namespace FlowEngine\Bootstrap;

use FlowEngine\Infrastructure\Analyzer\FilesystemProjectScanner;

/**
 * Raízes de código declaradas em `autoload` do composer.json (psr-4 e classmap).
 *
 * Só diretórios que existem; `autoload-dev` fica de fora (testes não entram no scan).
 */
final class ComposerAutoloadRoots
{
    // Saída de build, assets públicos e dados: no Laravel, database/factories e seeders.
    public const NON_SOURCE_DIRS = ['public', 'storage', 'bootstrap', 'database', 'docs'];

    /**
     * @return array<string, string> diretório relativo => namespace
     */
    public function psr4(string $projectPath): array
    {
        $roots = [];
        foreach ($this->autoload($projectPath)['psr-4'] ?? [] as $namespace => $paths) {
            foreach ((array) $paths as $path) {
                $root = is_string($path) ? $this->sourceDir($projectPath, $path) : null;
                if ($root !== null && is_string($namespace)) {
                    $roots[$root] ??= $namespace;
                }
            }
        }

        return $roots;
    }

    /**
     * @return string[] diretórios relativos (arquivos avulsos do classmap são ignorados)
     */
    public function classmap(string $projectPath): array
    {
        $roots = [];
        foreach ((array) ($this->autoload($projectPath)['classmap'] ?? []) as $path) {
            $root = is_string($path) ? $this->sourceDir($projectPath, $path) : null;
            if ($root !== null) {
                $roots[] = $root;
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * Raízes psr-4 que o scan não alcança: fora de todo include ou dentro de um exclude.
     *
     * @param string[] $include
     * @param string[] $exclude
     * @return array<string, string> diretório relativo => namespace
     */
    public function psr4OutsideScan(string $projectPath, array $include, array $exclude): array
    {
        $include = array_map(fn(string $path): string => $this->normalize($path), $include);
        $detector = new ProjectProfileDetector();

        return array_filter(
            $this->psr4($projectPath),
            fn(string $root): bool => !self::covers($include, $root)
                || $detector->isIgnored($root, FilesystemProjectScanner::effectiveIgnoredPaths($exclude)),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * True quando algum dos diretórios em $dirs contém $path (ou é ele).
     *
     * @param string[] $dirs
     */
    public static function covers(array $dirs, string $path): bool
    {
        // Windows: `App` e `app` são a mesma pasta.
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $dirs = array_map('strtolower', $dirs);
        }

        foreach ($dirs as $dir) {
            if ($dir === '.' || $dir === $path || str_starts_with($path, $dir . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function autoload(string $projectPath): array
    {
        $raw = @file_get_contents($projectPath . DIRECTORY_SEPARATOR . 'composer.json');
        $composer = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($composer) && is_array($composer['autoload'] ?? null) ? $composer['autoload'] : [];
    }

    private function sourceDir(string $projectPath, string $path): ?string
    {
        $root = $this->normalize($path);
        if (!is_dir($projectPath . DIRECTORY_SEPARATOR . $root)) {
            return null;
        }

        $root = $this->onDiskSpelling($projectPath, $root);
        $first = strtolower(explode('/', $root)[0]);

        if ($first === 'vendor' || in_array($first, self::NON_SOURCE_DIRS, true)) {
            return null;
        }

        return $root;
    }

    /**
     * Grafia real das pastas: no Windows `App/` acha `app/`, e o include precisa sair igual ao disco.
     */
    private function onDiskSpelling(string $projectPath, string $root): string
    {
        if ($root === '.') {
            return $root;
        }

        $current = $projectPath;
        $segments = [];
        foreach (explode('/', $root) as $segment) {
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

    private function normalize(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }
        $path = trim($path, '/');

        return $path === '' ? '.' : $path;
    }
}
