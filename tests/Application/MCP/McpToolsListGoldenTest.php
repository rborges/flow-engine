<?php

namespace Tests\Application\MCP;

use FlowEngine\Application\MCP\McpServer;
use PHPUnit\Framework\TestCase;

/**
 * Freezes the tools/list contract (names, descriptions, inputSchema, annotations and order)
 * byte for byte, so a refactor of the tool definitions cannot change what clients see.
 */
class McpToolsListGoldenTest extends TestCase
{
    private const GOLDEN = __DIR__ . '/../../fixtures/mcp/tools-list.golden.json';

    public static function encode(array $result): string
    {
        return json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    public function test_tools_list_matches_golden_fixture_byte_for_byte(): void
    {
        $response = (new McpServer())->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        // Line endings normalized: a Windows checkout with core.autocrlf may turn the fixture into CRLF.
        $golden = str_replace("\r\n", "\n", (string) file_get_contents(self::GOLDEN));

        $this->assertSame($golden, self::encode($response['result']));
    }
}
