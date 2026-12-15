<?php

namespace Tests\Application\CLI;

use PHPUnit\Framework\TestCase;

/**
 * #48: when the path of `scan.include` does not exist the report must say so instead of printing
 * "Total nodes 0" as if it were a result.
 */
final class MissingScanIncludeCliTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cli-missing-include-' . uniqid();
        mkdir($this->tmp . '/project', 0777, true);
        file_put_contents($this->tmp . '/project/notes.md', "# not code\n");
        file_put_contents($this->tmp . '/project/flow-engine.json', '{"version": "1.0", "context": {"type": "composer"}, "scan": {"include": ["src"], "extensions": ["php"]}}');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function test_context_minimal_warns_on_stderr_that_the_include_does_not_exist(): void
    {
        [$code, $stdout, $stderr] = $this->runCli(['context', $this->tmp . '/project', '--minimal']);

        // Warning, not error: the exit-code contract reserves non-zero for failed commands.
        $this->assertSame(0, $code, $stderr);
        $this->assertNotSame('', $stdout);
        $this->assertStringContainsString("WARNING: scan.include path not found: 'src'", $stderr);
        $this->assertStringContainsString('`init`', $stderr);
    }

    public function test_json_output_carries_the_warning(): void
    {
        [$code, $stdout] = $this->runCli(['nodes', $this->tmp . '/project']);

        $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $code);
        $this->assertSame([], $payload['nodes']);
        $this->assertStringContainsString("scan.include path not found: 'src'", implode("\n", $payload['warnings'] ?? []));
    }

    public function test_existing_include_without_any_source_file_says_zero_files_were_scanned(): void
    {
        mkdir($this->tmp . '/project/src');

        [$code, , $stderr] = $this->runCli(['context', $this->tmp . '/project', '--minimal']);

        $this->assertSame(0, $code, $stderr);
        $this->assertStringContainsString("WARNING: 0 source files scanned (scan.include: 'src'; scan.extensions: php)", $stderr);
        $this->assertStringNotContainsString('not found', $stderr);
    }

    public function test_code_outside_a_missing_include_keeps_one_warning_that_names_both(): void
    {
        file_put_contents($this->tmp . '/project/tool.php', "<?php\nfunction tool() {}\n");

        [$code, $stdout] = $this->runCli(['nodes', $this->tmp . '/project']);

        $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $code);
        $this->assertCount(1, $payload['warnings'] ?? []);
        $this->assertStringContainsString('0 nodes from 1 source files', $payload['warnings'][0]);
        $this->assertStringContainsString("scan.include path not found: 'src'", $payload['warnings'][0]);
    }

    /**
     * @param array<int, string> $args
     * @return array{0:int,1:string,2:string}
     */
    private function runCli(array $args): array
    {
        $engine = realpath(__DIR__ . '/../../../bin/engine.php');
        $this->assertNotFalse($engine);

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($engine) . ' '
            . implode(' ', array_map('escapeshellarg', $args));

        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname($engine),
            array_merge(getenv(), ['FLOW_ENGINE_STATE_DIR' => $this->tmp . '/state']),
        );
        $this->assertIsResource($process);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
