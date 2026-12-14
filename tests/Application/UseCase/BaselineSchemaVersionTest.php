<?php

namespace Tests\Application\UseCase;

use FlowEngine\Application\UseCase\AnalyzeArchitecture;
use FlowEngine\Application\UseCase\AnalyzeComplexity;
use FlowEngine\Application\UseCase\AnalyzeCycles;
use FlowEngine\Application\UseCase\AnalyzeMetrics;
use FlowEngine\Application\UseCase\AnalyzeOrphans;
use FlowEngine\Application\UseCase\CompareSnapshots;
use FlowEngine\Application\UseCase\DetectDrift;
use FlowEngine\Application\UseCase\PredictViolations;
use FlowEngine\Application\UseCase\SaveSnapshot;
use FlowEngine\Domain\Analysis\IncompatibleBaselineException;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeIdFormat;
use FlowEngine\Infrastructure\Cache\SnapshotStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryFlowRepository;
use Tests\Support\TestProjectContext;

/**
 * T29: baselines carry the analyzer schema version; mismatches never read as a real diff.
 */
final class BaselineSchemaVersionTest extends TestCase
{
    private string $tmpDir;
    private string $stateDir;
    private string|false $previousStateDir;
    private SnapshotStore $store;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/baseline-version-' . uniqid();
        $this->stateDir = $this->tmpDir . '/state';
        mkdir($this->tmpDir . '/project', 0777, true);
        $this->previousStateDir = getenv('FLOW_ENGINE_STATE_DIR');
        putenv('FLOW_ENGINE_STATE_DIR=' . $this->stateDir);
        $this->store = new SnapshotStore(new TestProjectContext($this->tmpDir . '/project'));
    }

    protected function tearDown(): void
    {
        putenv($this->previousStateDir === false ? 'FLOW_ENGINE_STATE_DIR' : 'FLOW_ENGINE_STATE_DIR=' . $this->previousStateDir);
        $this->removeDir($this->tmpDir);
    }

    public function test_analyzer_schema_version_is_the_node_id_format_not_the_cache_schema(): void
    {
        $this->assertSame('2', NodeIdFormat::VERSION);
        $this->assertSame(NodeIdFormat::VERSION, $this->store->analyzerSchemaVersion());
    }

    public function test_saved_snapshot_records_analyzer_schema_version(): void
    {
        $repo = $this->repository();

        (new SaveSnapshot(
            new AnalyzeMetrics($repo),
            new AnalyzeComplexity($repo),
            new AnalyzeCycles($repo),
            new AnalyzeArchitecture($repo),
            new AnalyzeOrphans($repo),
            $this->store
        ))->execute('fresh');

        $this->assertSame(NodeIdFormat::VERSION, $this->store->load('fresh')['analyzerSchemaVersion']);
    }

    public function test_compare_marks_baseline_without_version_as_not_comparable(): void
    {
        $this->store->save('legacy', ['metrics' => ['totalNodes' => 1]]);

        $dto = $this->compareSnapshots()->execute('legacy');

        $this->assertFalse($dto->comparable);
        $this->assertSame(
            'baseline `legacy` saved with node-id format `none`, current `' . NodeIdFormat::VERSION
            . '`; save it again with `composer gate:baseline`',
            $dto->warnings[0]
        );
        $this->assertSame([], $dto->metrics);
        $this->assertSame([], $dto->violations['new']);
        $this->assertFalse($dto->toArray()['comparable']);
    }

    public function test_compare_marks_baseline_with_other_version_as_not_comparable(): void
    {
        $this->store->save('old', ['analyzerSchemaVersion' => 'v0.0.1', 'metrics' => ['totalNodes' => 1]]);

        $dto = $this->compareSnapshots()->execute('old');

        $this->assertFalse($dto->comparable);
        $this->assertStringContainsString('node-id format `v0.0.1`', $dto->warnings[0]);
    }

    public function test_compare_with_current_version_is_comparable(): void
    {
        $this->store->save('ok', [
            'analyzerSchemaVersion' => NodeIdFormat::VERSION,
            'metrics' => ['totalNodes' => 1],
        ]);

        $dto = $this->compareSnapshots()->execute('ok');

        $this->assertTrue($dto->comparable);
        $this->assertSame([], $dto->warnings);
    }

    public function test_gate_with_baseline_without_version_throws_explicit_message(): void
    {
        $this->store->save('legacy', ['architecture' => ['violations' => []]]);

        $this->expectException(IncompatibleBaselineException::class);
        $this->expectExceptionMessage('save it again with `composer gate:baseline`');

        (new PredictViolations(new AnalyzeArchitecture($this->repository()), $this->store))
            ->execute('new', 'legacy');
    }

    public function test_drift_with_baseline_without_version_reports_error(): void
    {
        $this->store->save('legacy', ['metrics' => []]);

        $result = (new DetectDrift($this->store))->execute('legacy', []);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('node-id format `none`', $result['message']);
    }

    public function test_cli_gate_exits_non_zero_when_baseline_has_no_version(): void
    {
        $project = $this->tmpDir . '/project';
        mkdir($project . '/src', 0777, true);
        file_put_contents($project . '/src/B.php', "<?php\nnamespace A;\nclass B { public function m(): void {} }\n");
        (new SnapshotStore(new TestProjectContext($project)))->save('legacy', ['architecture' => ['violations' => []]]);

        $engine = realpath(__DIR__ . '/../../../bin/engine.php');
        self::assertNotFalse($engine);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($engine) . ' architecture-gate '
            . escapeshellarg($project) . ' --fail-on=new --baseline=legacy --format=json';
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['FLOW_ENGINE_STATE_DIR' => $this->stateDir, 'PATH' => (string) getenv('PATH')]
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(1, proc_close($process));
        $this->assertStringContainsString('save it again with `composer gate:baseline`', $stderr);
    }

    private function repository(): InMemoryFlowRepository
    {
        return new InMemoryFlowRepository([new Node('App\\Service', 'handle', __FILE__, 1)]);
    }

    private function compareSnapshots(): CompareSnapshots
    {
        $repo = $this->repository();

        return new CompareSnapshots(
            new AnalyzeMetrics($repo),
            new AnalyzeComplexity($repo),
            new AnalyzeCycles($repo),
            new AnalyzeArchitecture($repo),
            new AnalyzeOrphans($repo),
            $this->store
        );
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $item) {
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
