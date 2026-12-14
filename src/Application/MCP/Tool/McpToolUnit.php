<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\MCP\McpTool;

/** One MCP tool: its tools/list definition and, beside it, the handler that serves tools/call. */
interface McpToolUnit
{
    public function definition(): McpTool;

    /** @param array<string, mixed> $args */
    public function handle(array $args): string;
}
