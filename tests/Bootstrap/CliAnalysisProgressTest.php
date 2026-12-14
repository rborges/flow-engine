<?php

namespace Tests\Bootstrap;

use FlowEngine\Bootstrap\CliAnalysisProgress;
use FlowEngine\Bootstrap\Container;
use PHPUnit\Framework\TestCase;

/**
 * Issue #47: a análise fria da CLI num projeto grande ficava minutos calada no stderr, e um timeout
 * parecia travamento. Ela imprime o mesmo progresso do MCP, só no stderr, depois de um atraso.
 */
final class CliAnalysisProgressTest extends TestCase
{
    /** @var resource */
    private $stream;

    private float $now = 100.0;

    protected function setUp(): void
    {
        $this->stream = fopen('php://memory', 'w+');
    }

    protected function tearDown(): void
    {
        CliAnalysisProgress::disable();
    }

    public function test_a_short_analysis_stays_silent(): void
    {
        $progress = $this->progress();

        $progress->report('parse', 0, 3);
        $this->now += 0.5;
        $progress->report('parse', 2, 3);
        $progress->report('graph', 3, 3);

        $this->assertSame('', $this->written());
    }

    public function test_a_long_analysis_prints_throttled_lines_and_the_graph_phase(): void
    {
        $progress = $this->progress();

        $progress->report('parse', 0, 4000);
        $this->now += 2.5;
        $progress->report('parse', 900, 4000);
        $this->now += 0.5;
        $progress->report('parse', 1000, 4000);
        $this->now += 2.0;
        $progress->report('parse', 2500, 4000);
        $progress->report('graph', 4000, 4000);

        $this->assertSame(
            "flow-engine: analysis: parsing files 900/4000\n"
            . "flow-engine: analysis: parsing files 2500/4000\n"
            . "flow-engine: analysis: parsed 4000 files, building graph\n",
            $this->written()
        );
    }

    public function test_container_reports_cold_analysis_progress_when_enabled(): void
    {
        $root = sys_get_temp_dir() . '/cli-progress-' . uniqid();
        mkdir($root . '/src', 0777, true);
        file_put_contents($root . '/src/A.php', "<?php\nnamespace App;\nclass A { public function a(): void {} }\n");
        file_put_contents($root . '/src/B.php', "<?php\nnamespace App;\nclass B { public function b(): void {} }\n");

        try {
            CliAnalysisProgress::enable(new CliAnalysisProgress($this->stream, fn(): float => $this->now, 0.0, 0.0));
            (new Container($root, false, false))->analyzeProject()->execute();

            $this->assertSame(
                "flow-engine: analysis: parsing files 0/2\n"
                . "flow-engine: analysis: parsing files 1/2\n"
                . "flow-engine: analysis: parsed 2 files, building graph\n",
                $this->written()
            );
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function test_disabled_progress_leaves_the_container_silent(): void
    {
        $root = sys_get_temp_dir() . '/cli-progress-' . uniqid();
        mkdir($root . '/src', 0777, true);
        file_put_contents($root . '/src/A.php', "<?php\nnamespace App;\nclass A { public function a(): void {} }\n");

        try {
            CliAnalysisProgress::disable();
            (new Container($root, false, false))->analyzeProject()->execute();

            $this->assertSame('', $this->written());
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    private function progress(): CliAnalysisProgress
    {
        return new CliAnalysisProgress($this->stream, fn(): float => $this->now, 2.0, 2.0);
    }

    private function written(): string
    {
        rewind($this->stream);

        return (string) stream_get_contents($this->stream);
    }
}
