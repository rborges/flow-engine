<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\MCP\McpTool;

/** `flow_refactor_plan`: Refactor plan of one node grounded in the analyzed graph. */
final class FlowRefactorPlanTool implements McpToolUnit
{
    public function __construct(
        private McpProjectLoader $projects,
        private McpToolOutput $output,
        private string $supportSummary,
    ) {}

    public function definition(): McpTool
    {
        return new McpTool(
            name: 'flow_refactor_plan',
            description: '[ON-DEMAND] Use only after you have identified the specific node that should change. Returns a deterministic refactor plan grounded in the analyzed graph. ' . $this->supportSummary,
            inputSchema: [
                'type'       => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Absolute path to the project root.'],
                    'node'    => ['type' => 'string', 'description' => McpTools::NODE_ID_DESCRIPTION],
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
        $dto = $container->generateRefactorPlan()->execute($args['node']);

        $payload = $this->output->attachProjectWarnings($dto->toArray(), $container, $stalenessReport);

        return $this->output->encodeJson(
            $this->output->attachMetadataOnly($payload, $container->configResolution()),
            JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );
    }
}
