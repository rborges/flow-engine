<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\AI\Export\ExportOptions;
use FlowEngine\Application\MCP\McpTool;

/** `flow_context`: Architectural context of an area, namespace or entrypoint subgraph, as Markdown. */
final class FlowContextTool implements McpToolUnit
{
    public function __construct(
        private McpProjectLoader $projects,
        private McpToolOutput $output,
        private MinimalContextMarkdown $minimalContext,
        private string $supportSummary,
    ) {}

    public function definition(): McpTool
    {
        return new McpTool(
            name: 'flow_context',
            description: '[STEP 3 - SECONDARY] Use after flow_map ONLY when the target is an area, namespace, or entrypoint subgraph (not a single node). For single-node inspection prefer flow_lookup or flow_find. Returns focused architectural context as Markdown for one project. ' . $this->supportSummary,
            inputSchema: [
                'type'       => 'object',
                'properties' => [
                    'project'    => ['type' => 'string', 'description' => 'Absolute path to the project root.'],
                    'entrypoint' => ['type' => 'string', 'description' => 'Optional entrypoint identifier (FQN, e.g. PHP `Namespace\\Class::method` or `<lang>:<module.path>::<member>` such as `typescript:user%2Eservice.UserService::getUser`) to scope the context subgraph.'],
                    'namespace'  => ['type' => 'string', 'description' => 'Optional namespace filter.'],
                    'minimal'    => ['type' => 'boolean', 'description' => 'When true, return a compact context (metrics only).'],
                ],
                'required' => ['project'],
            ],
            handler: $this->handle(...),
        );
    }

    /** @param array<string, mixed> $args */
    public function handle(array $args): string
    {
        [$container, $stalenessReport] = $this->projects->prepare((string) $args['project']);

        $minimal    = (bool) ($args['minimal'] ?? false);
        $entrypoint = $args['entrypoint'] ?? null;
        $namespace  = $args['namespace'] ?? null;

        if ($minimal) {
            $markdown = $this->minimalContext->build(
                $container->getFlow(),
                is_string($entrypoint) && $entrypoint !== '' ? $entrypoint : null,
                is_string($namespace) && $namespace !== '' ? $namespace : null
            );

            $markdown = $this->output->prefixContextFallbackNote($markdown, $container->configResolution());
            return $this->output->prefixProjectWarnings($markdown, $container, $stalenessReport);
        }

        $options = $minimal ? ExportOptions::minimal() : ExportOptions::all();

        if ($entrypoint !== null || $namespace !== null) {
            $options = new ExportOptions(
                includeMetrics:      !$minimal,
                includeComplexity:   !$minimal,
                includeCycles:       !$minimal,
                includeArchitecture: !$minimal,
                includeOrphans:      !$minimal,
                focusNamespace:      $namespace,
                entrypoint:          $entrypoint,
            );
        }

        $dto = $container->exportContext()->execute($options);
        $markdown = $dto->markdown;

        $markdown = $this->output->prefixContextFallbackNote($markdown, $container->configResolution());
        return $this->output->prefixProjectWarnings($markdown, $container, $stalenessReport);
    }
}
