<?php

namespace Tests\Application\CLI;

use FlowEngine\Infrastructure\Cache\SnapshotStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestProjectContext;

final class CliExitCodeContractTest extends TestCase
{
    public function test_missing_arguments_return_non_zero_exit_code(): void
    {
        [$code] = $this->runCli(['bugs']);
        $this->assertSame(1, $code);
    }

    public function test_missing_required_option_return_non_zero_exit_code(): void
    {
        [$code] = $this->runCli(['impact-report', '.']);
        $this->assertSame(1, $code);
    }

    public function test_invalid_option_value_return_non_zero_exit_code(): void
    {
        [$code] = $this->runCli(['remediation-proposals', '.', '--format=xml']);
        $this->assertSame(1, $code);
    }

    public function test_snapshot_compare_exits_non_zero_when_baseline_is_not_comparable(): void
    {
        $tmp = sys_get_temp_dir() . '/cli-snapshot-' . uniqid();
        $project = $tmp . '/project';
        mkdir($project . '/src', 0777, true);
        file_put_contents($project . '/src/A.php', "<?php\nnamespace App;\nclass A { public function a(): void {} }\n");

        $previous = getenv('FLOW_ENGINE_STATE_DIR');
        putenv('FLOW_ENGINE_STATE_DIR=' . $tmp . '/state');

        try {
            // Baseline without analyzerSchemaVersion: saved by an older engine.
            (new SnapshotStore(new TestProjectContext($project)))->save('legacy', ['metrics' => ['totalNodes' => 1]]);

            [$code, $stdout] = $this->runCli(['snapshot', $project, '--compare=legacy']);

            $this->assertStringContainsString('"comparable": false', $stdout);
            $this->assertSame(1, $code);

            // A snapshot saved by this engine stays comparable and exits 0.
            [$saveCode] = $this->runCli(['snapshot', $project, '--save=fresh']);
            $this->assertSame(0, $saveCode);
            [$okCode, $okOut] = $this->runCli(['snapshot', $project, '--compare=fresh']);
            $this->assertStringContainsString('"comparable": true', $okOut);
            $this->assertSame(0, $okCode);
        } finally {
            putenv($previous === false ? 'FLOW_ENGINE_STATE_DIR' : 'FLOW_ENGINE_STATE_DIR=' . $previous);
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    /**
     * @param array<int, string> $args
     * @return array{0:int,1:string,2:string}
     */
    private function runCli(array $args): array
    {
        $engine = realpath(__DIR__ . '/../../../bin/engine.php');
        self::assertNotFalse($engine);

        $parts = array_map(
            static fn(string $arg): string => escapeshellarg($arg),
            $args
        );
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($engine) . ' ' . implode(' ', $parts);

        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptorSpec, $pipes, dirname($engine));
        self::assertIsResource($process);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [$exitCode, $stdout, $stderr];
    }
}
