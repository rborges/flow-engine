<?php

declare(strict_types=1);

namespace Tests\Application\MCP;

use PHPUnit\Framework\TestCase;

/**
 * Real `engine.php mcp` process: cold analysis progress must reach stderr and
 * `notifications/progress`, and STDOUT must stay pure JSON-RPC.
 */
final class McpProcessProgressTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!self::shellOnPath()) {
            self::markTestSkipped('sh not found on PATH: these tests start the server through sh -c.');
        }
        $this->dir = sys_get_temp_dir() . '/fe-mcp-progress-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/proj/src', 0777, true);
        mkdir($this->dir . '/state', 0777, true);
        file_put_contents($this->dir . '/proj/src/A.php', "<?php\nnamespace App;\nclass A { public function run(): void { (new B())->go(); } }\n");
        file_put_contents($this->dir . '/proj/src/B.php', "<?php\nnamespace App;\nclass B { public function go(): void {} }\n");
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir) || !is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    public function test_cold_call_reports_progress_and_stdout_stays_json_rpc(): void
    {
        $engine = dirname(__DIR__, 3) . '/bin/engine.php';
        $proc = proc_open(
            // Through sh (not exec'd): the server exits when its parent is PID 1, which is the
            // case when this test itself runs as PID 1 of a container.
            ['sh', '-c', escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($engine) . ' mcp; exit 0'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['FLOW_ENGINE_STATE_DIR' => $this->dir . '/state', 'HOME' => $this->dir, 'PATH' => (string) getenv('PATH')]
        );
        $this->assertIsResource($proc);

        $requests = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
                'name' => 'flow_find',
                '_meta' => ['progressToken' => 'tok-1'],
                'arguments' => ['project' => $this->dir . '/proj', 'query' => 'App\\A'],
            ]],
        ];
        foreach ($requests as $r) {
            fwrite($pipes[0], json_encode($r) . "\n");
        }
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        proc_close($proc);

        $lines = array_values(array_filter(explode("\n", $stdout), static fn(string $l): bool => $l !== ''));
        $this->assertNotEmpty($lines, 'stderr: ' . $stderr);
        $methods = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded, 'STDOUT line is not JSON: ' . $line);
            $this->assertSame('2.0', $decoded['jsonrpc'] ?? null);
            if (isset($decoded['method'])) {
                $methods[] = $decoded['method'];
                $this->assertSame('tok-1', $decoded['params']['progressToken']);
            }
        }
        $this->assertContains('notifications/progress', $methods);
        $this->assertStringContainsString('flow-engine: analysis: parsing files', $stderr);
    }

    public function test_sigterm_stops_the_server(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('ext-pcntl not available; the server cannot install signal handlers.');
        }

        $engine = dirname(__DIR__, 3) . '/bin/engine.php';
        $proc = proc_open(['sh', '-c', escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($engine) . ' mcp; exit 0'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);

        fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => new \stdClass()]) . "\n");
        $this->assertNotFalse(fgets($pipes[1]), 'server did not answer initialize');

        // proc_terminate hits the sh wrapper; signal the php child directly.
        exec('pkill -TERM -P ' . (int) proc_get_status($proc)['pid']);
        $deadline = microtime(true) + 5;
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        $this->assertFalse($status['running'], 'server kept running after SIGTERM');
        $this->assertSame(0, $status['exitcode']);
        proc_close($proc);
    }

    public function test_server_started_under_a_parent_that_is_child_of_init_keeps_answering(): void
    {
        $engine = dirname(__DIR__, 3) . '/bin/engine.php';
        // sh wrapper (not exec'd) is the server's parent; whatever the wrapper's own parent is must not matter.
        $proc = proc_open(
            ['sh', '-c', escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($engine) . ' mcp; exit 0'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']) . "\n");
        $line = fgets($pipes[1]);
        $this->assertIsString($line);
        $this->assertSame(1, json_decode($line, true)['id']);
        fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']) . "\n");
        $this->assertIsString(fgets($pipes[1]));
        fclose($pipes[0]);
        proc_close($proc);
    }

    private static function shellOnPath(): bool
    {
        $name = DIRECTORY_SEPARATOR === '\\' ? 'sh.exe' : 'sh';
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir . DIRECTORY_SEPARATOR . $name)) {
                return true;
            }
        }

        return false;
    }
}
