<?php

namespace Tests\Application\MCP;

use FlowEngine\Application\MCP\McpServer;
use FlowEngine\Application\MCP\Tool\McpToolUnit;
use FlowEngine\Application\MCP\Tool\McpTools;
use PHPUnit\Framework\TestCase;

class McpToolsTest extends TestCase
{
    public function test_each_tool_is_its_own_unit_in_tools_list_order(): void
    {
        $units = McpTools::all(static function (string $phase, int $done, int $total): void {});

        $response = (new McpServer())->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $listed = array_column($response['result']['tools'], 'name');

        $this->assertContainsOnlyInstancesOf(McpToolUnit::class, $units);
        $this->assertSame($listed, array_map(static fn(McpToolUnit $unit): string => $unit->definition()->name, $units));
        $classes = array_map(static fn(McpToolUnit $unit): string => $unit::class, $units);
        $this->assertSame($classes, array_values(array_unique($classes)), 'one class per tool');
    }
}
