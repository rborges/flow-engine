<?php

namespace Tests\Application\CLI;

use PHPUnit\Framework\TestCase;

/**
 * T28: warnings de análise (os mesmos que o MCP devolve) chegam a toda saída da CLI.
 */
final class AnalysisWarningsCliTest extends TestCase
{
    private string $tmp;
    private string $project;
    private string $state;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cli-warnings-' . uniqid();
        $this->project = $this->tmp . '/project';
        $this->state = $this->tmp . '/state';
        mkdir($this->project . '/src', 0777, true);
        file_put_contents($this->project . '/flow-engine.json', '{"version": "1.0", "context": {"type": "composer"}, "scan": {"include": ["src"], "extensions": ["php"]}}');
        file_put_contents(
            $this->project . '/src/A.php',
            "<?php\nnamespace App;\nclass A { public function a(): void {} }\n"
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function test_json_output_carries_warnings_when_the_cache_is_corrupt(): void
    {
        $this->corruptTheFlowCache();

        [$code, $stdout, $stderr] = $this->runCli(['metrics', $this->project]);

        $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $code);
        $this->assertNotEmpty($payload['warnings'] ?? []);
        $this->assertStringContainsString('Flow cache is corrupt', $payload['warnings'][0]);
        $this->assertStringNotContainsString('WARNING:', $stderr, 'JSON carries the warning; stderr stays clean');
    }

    public function test_text_output_sends_warnings_to_stderr_with_prefix(): void
    {
        $this->corruptTheFlowCache();

        [$code, $stdout, $stderr] = $this->runCli(['metrics', $this->project, '--context']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('## Metrics', $stdout);
        $this->assertStringNotContainsString('Flow cache is corrupt', $stdout);
        $this->assertMatchesRegularExpression('/^WARNING: Flow cache is corrupt/m', $stderr);
    }

    public function test_every_analysis_command_reports_the_warning(): void
    {
        foreach (['analyze', 'complexity', 'cycles', 'architecture', 'orphans', 'nodes'] as $command) {
            $this->corruptTheFlowCache();

            [, $stdout] = $this->runCli([$command, $this->project]);

            $payload = json_decode($stdout, true);
            $this->assertIsArray($payload, "{$command} must print JSON");
            $this->assertNotEmpty($payload['warnings'] ?? [], "{$command} must carry warnings");
        }
    }

    public function test_clean_analysis_keeps_the_output_contract_without_a_warnings_field(): void
    {
        [$code, $stdout, $stderr] = $this->runCli(['metrics', $this->project]);

        $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $code);
        $this->assertArrayNotHasKey('warnings', $payload);
        $this->assertSame('', $stderr);
    }

    private function corruptTheFlowCache(): void
    {
        $this->runCli(['metrics', $this->project]);

        $cacheFiles = glob($this->state . '/*/.flow-engine/cache/flow.json.gz') ?: [];
        $this->assertNotEmpty($cacheFiles, 'the first run must have written the flow cache');
        file_put_contents($cacheFiles[0], 'not a gzip payload');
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
            array_merge(getenv(), ['FLOW_ENGINE_STATE_DIR' => $this->state]),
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
