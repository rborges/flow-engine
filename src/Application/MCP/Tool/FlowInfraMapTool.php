<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\MCP\McpTool;
use FlowEngine\Bootstrap\InfraServices;

/** `flow_infra_map`: Read-only infrastructure graph (Docker, proxy, scripts, files). */
final class FlowInfraMapTool implements McpToolUnit
{
    public function __construct(
        private McpToolArguments $arguments,
        private McpToolOutput $output,
    ) {}

    public function definition(): McpTool
    {
        return new McpTool(
            name: 'flow_infra_map',
            description: '[STEP 1B - INFRASTRUCTURE] Use when flow_map finds few/no analyzable code nodes or when you need Docker, compose, proxy, crawl rules, scripts, and file inventory. Returns a read-only infrastructure graph for one project or a flow-services catalog. It never executes Docker, scripts, or services.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Absolute path to one project root. Mutually exclusive with catalog.'],
                    'catalog' => ['type' => 'string', 'description' => 'Path to a flow-services.json catalog. Mutually exclusive with project.'],
                    'scope' => ['type' => 'string', 'description' => 'Optional scope: auto, single, or catalog.'],
                    'mode' => ['type' => 'string', 'description' => 'Optional mode: summary or full. Default: summary.'],
                    'sections' => [
                        'oneOf' => [
                            ['type' => 'string'],
                            [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                        ],
                        'description' => 'Optional sections: all, files, docker, proxy, web, scripts. Accepts comma-separated string or array.',
                    ],
                ],
            ],
            handler: $this->handle(...),
        );
    }

    /** @param array<string, mixed> $args */
    public function handle(array $args): string
    {
        $scope = $this->arguments->resolveScope($args);
        $mode = $this->arguments->normalizeMode($args['mode'] ?? 'summary');
        $sections = $this->normalizeInfraSections($args['sections'] ?? ['all']);
        $builder = (new InfraServices())->infraMapBuilder();

        $jsonFlags = $mode === 'summary'
            ? JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            : JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        if ($scope === 'catalog') {
            $catalogPath = $this->arguments->normalizeCatalogPath((string) ($args['catalog'] ?? ''));

            return $this->output->encodeJson(
                $builder->buildForCatalog($catalogPath, $mode, $sections),
                $jsonFlags
            );
        }

        $projectPath = $this->arguments->normalizeProjectPath((string) ($args['project'] ?? ''));
        $this->arguments->assertProjectPathExists($projectPath);

        return $this->output->encodeJson(
            $builder->buildForProject($projectPath, $mode, $sections),
            $jsonFlags
        );
    }

    /**
     * @return string[]
     */
    private function normalizeInfraSections(mixed $value): array
    {
        if (is_string($value)) {
            $items = preg_split('/\s*,\s*/', $value) ?: [];
        } elseif (is_array($value)) {
            $items = $value;
        } else {
            throw new \InvalidArgumentException('sections must be a comma-separated string or an array.');
        }

        $sections = [];
        foreach ($items as $item) {
            $section = strtolower(trim((string) $item));
            if ($section === '') {
                continue;
            }
            if ($section === 'all') {
                return ['all'];
            }
            if (!in_array($section, ['files', 'docker', 'proxy', 'web', 'scripts'], true)) {
                throw new \InvalidArgumentException('Invalid sections value. Use all, files, docker, proxy, web, or scripts.');
            }
            $sections[] = $section;
        }

        return $sections === [] ? ['all'] : array_values(array_unique($sections));
    }
}
