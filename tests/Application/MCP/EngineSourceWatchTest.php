<?php

namespace Tests\Application\MCP;

use FlowEngine\Application\MCP\EngineSourceWatch;
use FlowEngine\Application\MCP\McpServer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A long-lived server whose source changed on disk mixes loaded and new classes: the answer says so.
 * Separate processes: the change also isolates the (static) analysis signature.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EngineSourceWatchTest extends TestCase
{
    private string $src;

    protected function setUp(): void
    {
        $this->src = sys_get_temp_dir() . '/engine-source-watch-' . uniqid();
        mkdir($this->src . '/Sub', 0777, true);
        file_put_contents($this->src . '/A.php', '<?php // a');
        file_put_contents($this->src . '/Sub/B.php', '<?php // b');
    }

    protected function tearDown(): void
    {
        foreach (['/A.php', '/C.php', '/notes.txt', '/Sub/B.php'] as $file) {
            @unlink($this->src . $file);
        }
        @rmdir($this->src . '/Sub');
        @rmdir($this->src);
    }

    public function test_unchanged_source_adds_nothing(): void
    {
        $server = new McpServer(new EngineSourceWatch($this->src));
        file_put_contents($this->src . '/notes.txt', 'not code');

        self::assertCount(1, $this->call($server)['content']);
    }

    public function test_a_changed_created_or_removed_file_adds_the_notice_in_its_own_block(): void
    {
        $changes = [
            'changed' => fn() => file_put_contents($this->src . '/A.php', '<?php // longer content'),
            'created' => fn() => file_put_contents($this->src . '/C.php', '<?php // c'),
            'removed' => fn() => unlink($this->src . '/Sub/B.php'),
        ];
        foreach ($changes as $name => $change) {
            $server = new McpServer(new EngineSourceWatch($this->src));
            $before = $this->call($server);
            $change();
            $after = $this->call($server);

            self::assertCount(2, $after['content'], $name);
            self::assertSame($before['content'][0], $after['content'][0], $name);
            self::assertStringContainsString('Restart the MCP server', $after['content'][1]['text'], $name);
        }
    }

    public function test_the_notice_also_follows_a_tool_error(): void
    {
        $server = new McpServer(new EngineSourceWatch($this->src));
        unlink($this->src . '/A.php');

        $result = $this->call($server);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Restart the MCP server', $result['content'][1]['text']);
    }

    public function test_a_missing_source_folder_is_a_change_not_a_crash(): void
    {
        $watch = new EngineSourceWatch($this->src);
        $this->tearDown();

        self::assertTrue($watch->changed());
    }

    public function test_a_wrong_source_folder_fails_at_start_instead_of_never_warning(): void
    {
        self::assertFalse(EngineSourceWatch::ofEngine()->changed());

        $this->expectException(\RuntimeException::class);
        new EngineSourceWatch($this->src . '/missing');
    }

    /**
     * An unknown tool: an error result that writes nothing to STDERR, which fails a separate process.
     *
     * @return array<string, mixed>
     */
    private function call(McpServer $server): array
    {
        return $server->dispatch([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'unknown_tool', 'arguments' => []],
        ])['result'];
    }
}
