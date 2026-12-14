<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\MCP\McpTool;

/** `flow_impact`: Blast radius (callers and callees) of one node. */
final class FlowImpactTool implements McpToolUnit
{
    public function __construct(
        private McpProjectLoader $projects,
        private McpToolOutput $output,
        private string $supportSummary,
    ) {}

    public function definition(): McpTool
    {
        return new McpTool(
            name: 'flow_impact',
            description: '[ON-DEMAND] Use only when you already identified a node you may change and need its blast radius (callers + callees). Returns deterministic caller/callee impact data as JSON. ' . $this->supportSummary,
            inputSchema: [
                'type'       => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Absolute path to the project root.'],
                    'node'    => ['type' => 'string', 'description' => McpTools::NODE_ID_DESCRIPTION . McpTools::APPROXIMATE_TARGET_NOTE],
                ],
                'required' => ['project', 'node'],
            ],
            handler: $this->handle(...),
        );
    }

    /** @param array<string, mixed> $args */
    public function handle(array $args): string
    {
        [$container, $stalenessReport] = $this->projects->prepare((string) $args['project']);
        $resolution = $this->output->resolveNodeTarget($container->getFlow(), (string) $args['node']);
        $dto = $container->assessNodeImpact()->execute((string) $resolution->id);

        $payload = $this->output->withResolvedTarget($dto->toArray(), $resolution);
        $payload = $this->output->attachProjectWarnings($payload, $container, $stalenessReport);

        return $this->output->encodeJson(
            $this->output->attachMetadataOnly($payload, $container->configResolution()),
            JSON_THROW_ON_ERROR
        );
    }
}
