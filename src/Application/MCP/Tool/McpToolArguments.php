<?php

namespace FlowEngine\Application\MCP\Tool;

/** Validation and normalization of the arguments shared by several MCP tools. */
final class McpToolArguments
{
    /**
     * @param array<string, mixed> $args
     * @return 'single'|'catalog'
     */
    public function resolveScope(array $args): string
    {
        $project = trim((string) ($args['project'] ?? ''));
        $catalog = trim((string) ($args['catalog'] ?? ''));
        $scope = strtolower(trim((string) ($args['scope'] ?? 'auto')));

        if ($project !== '' && $catalog !== '') {
            throw new \InvalidArgumentException('Provide either project or catalog, not both.');
        }

        if ($project === '' && $catalog === '') {
            throw new \InvalidArgumentException('Missing required parameter: project or catalog');
        }

        if ($scope !== '' && !in_array($scope, ['auto', 'single', 'catalog'], true)) {
            throw new \InvalidArgumentException('Invalid scope. Use auto, single, or catalog.');
        }

        return $scope === 'catalog' || ($scope === 'auto' && $catalog !== '')
            ? 'catalog'
            : 'single';
    }

    public function normalizeMode(mixed $value): string
    {
        $mode = strtolower(trim((string) $value));
        if ($mode === '') {
            return 'summary';
        }
        if (!in_array($mode, ['summary', 'full'], true)) {
            throw new \InvalidArgumentException('Invalid mode. Use summary or full.');
        }

        return $mode;
    }

    public function normalizeDepth(mixed $value): int
    {
        $depth = (int) $value;
        if ($depth < 1) {
            return 1;
        }

        return $depth;
    }

    public function normalizeProjectPath(string $projectPath): string
    {
        if ($projectPath === '') {
            throw new \InvalidArgumentException('Missing required parameter: project');
        }

        return realpath($projectPath) ?: $projectPath;
    }

    /**
     * Throw a JSON-RPC-style exception if the resolved project path is not an existing directory.
     */
    public function assertProjectPathExists(string $projectPath): void
    {
        if (!file_exists($projectPath)) {
            throw new \InvalidArgumentException("Project path does not exist: {$projectPath}");
        }
        if (!is_dir($projectPath)) {
            throw new \InvalidArgumentException("Project path is not a directory: {$projectPath}");
        }
        if (!is_readable($projectPath)) {
            throw new \InvalidArgumentException("Project path is not readable (permission denied): {$projectPath}");
        }
    }

    public function normalizeCatalogPath(string $catalogPath): string
    {
        if ($catalogPath === '') {
            throw new \InvalidArgumentException('Missing required parameter: catalog');
        }

        return realpath($catalogPath) ?: $catalogPath;
    }
}
