<?php

namespace Tests\Application\MCP;

use FlowEngine\Application\MCP\EngineSourceWatch;
use FlowEngine\Application\MCP\McpServer;
use FlowEngine\Infrastructure\Cache\AnalysisSignature;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A server running old classes must not store its analysis under the signature of the new code:
 * a restarted server would accept it. The signature is static, hence the separate processes.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class StaleServerCacheTest extends TestCase
{
    private string $src;

    protected function setUp(): void
    {
        $this->src = sys_get_temp_dir() . '/stale-server-cache-' . uniqid();
        mkdir($this->src);
        file_put_contents($this->src . '/A.php', '<?php // a');
    }

    protected function tearDown(): void
    {
        @unlink($this->src . '/A.php');
        @rmdir($this->src);
    }

    public function test_the_signature_is_the_shared_one_while_the_source_is_unchanged(): void
    {
        $server = new McpServer(new EngineSourceWatch($this->src));
        $shared = AnalysisSignature::compute();
        $this->call($server);

        self::assertSame($shared, AnalysisSignature::compute());
    }

    public function test_the_signature_is_private_and_stable_after_the_source_changed(): void
    {
        $server = new McpServer(new EngineSourceWatch($this->src));
        $shared = AnalysisSignature::compute();
        file_put_contents($this->src . '/A.php', '<?php // longer content');

        $this->call($server);
        $private = AnalysisSignature::compute();
        $this->call($server);

        self::assertNotSame($shared, $private);
        self::assertSame($private, AnalysisSignature::compute());
        self::assertNotSame(AnalysisSignature::compute('a'), AnalysisSignature::compute('b'));
    }

    public function test_the_shared_signature_is_taken_when_the_server_starts(): void
    {
        self::assertSame(0, AnalysisSignature::sourceHashCount());

        new McpServer(new EngineSourceWatch($this->src));

        // Taken later, it could describe code that this process did not load.
        self::assertGreaterThan(0, AnalysisSignature::sourceHashCount());
    }

    private function call(McpServer $server): void
    {
        $server->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'unknown_tool']]);
    }
}
