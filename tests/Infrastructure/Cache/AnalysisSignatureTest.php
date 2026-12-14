<?php

namespace Tests\Infrastructure\Cache;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Infrastructure\Cache\AnalysisSignature;
use PHPUnit\Framework\TestCase;

final class AnalysisSignatureTest extends TestCase
{
    private string $tmpDir;
    private string $originalStateDirectory;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/flow-engine-signature-test-' . uniqid('', true);
        mkdir($this->tmpDir . '/src', 0o755, true);
        file_put_contents($this->tmpDir . '/src/First.php', "<?php\nfunction first(): void {}\n");
        $this->originalStateDirectory = getenv('FLOW_ENGINE_STATE_DIR') ?: '';
        putenv('FLOW_ENGINE_STATE_DIR=' . $this->tmpDir . '/state');
    }

    protected function tearDown(): void
    {
        putenv($this->originalStateDirectory === ''
            ? 'FLOW_ENGINE_STATE_DIR'
            : 'FLOW_ENGINE_STATE_DIR=' . $this->originalStateDirectory);
        $this->removeDirectory($this->tmpDir);
    }

    public function test_heartbeats_after_the_first_do_not_rehash_engine_sources(): void
    {
        $container = new Container($this->tmpDir);
        $container->analyzeProject()->execute();

        // Each watch heartbeat builds a fresh container and checks the cache inputs.
        self::assertTrue((new Container($this->tmpDir))->areFlowCacheInputsCurrent());
        $afterFirstHeartbeat = AnalysisSignature::sourceHashCount();
        self::assertGreaterThan(0, $afterFirstHeartbeat);

        self::assertTrue((new Container($this->tmpDir))->areFlowCacheInputsCurrent());
        self::assertTrue((new Container($this->tmpDir))->areFlowCacheInputsCurrent());

        self::assertSame(0, AnalysisSignature::sourceHashCount() - $afterFirstHeartbeat);
    }

    public function test_memoized_signature_still_depends_on_runtime_context(): void
    {
        self::assertSame(AnalysisSignature::compute('a'), AnalysisSignature::compute('a'));
        self::assertNotSame(AnalysisSignature::compute('a'), AnalysisSignature::compute('b'));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
