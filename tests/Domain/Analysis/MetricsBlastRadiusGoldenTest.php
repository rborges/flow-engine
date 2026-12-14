<?php

namespace Tests\Domain\Analysis;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;
use Tests\Support\SyntheticPhpProject;

/**
 * Issue #47: o blast radius fazia uma BFS por nó (custo nós × alcance). As métricas do projeto
 * sintético, com cadeias longas e ciclos, ficam fixadas num golden gerado pela BFS original.
 */
final class MetricsBlastRadiusGoldenTest extends TestCase
{
    private const GOLDEN = __DIR__ . '/../../fixtures/metrics-golden/synthetic.json';

    public function test_metrics_of_the_synthetic_project_match_the_pinned_output(): void
    {
        $root = sys_get_temp_dir() . '/metrics-golden-' . uniqid();
        mkdir($root, 0777, true);

        try {
            SyntheticPhpProject::write($root, 40);
            $container = new Container($root, false, false);
            $container->analyzeProject()->execute();
            $flow = $container->getFlow();

            $metrics = new MetricsAnalyzer($flow);
            $actual = [];
            foreach ($flow->nodes() as $node) {
                $m = $metrics->metricsFor($node->id());
                $actual[] = [$m->nodeId, $m->fanIn, $m->fanOut, $m->blastRadius, $m->riskLevel];
            }

            if (getenv('FLOW_ENGINE_WRITE_GOLDEN') === '1') {
                file_put_contents(self::GOLDEN, json_encode($actual, JSON_UNESCAPED_SLASHES) . "\n");
            }

            $this->assertSame(json_decode((string) file_get_contents(self::GOLDEN), true), $actual);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** Conjuntos grandes (bitset) misturados com pequenos (lista) e um ciclo no fim da cadeia. */
    public function test_blast_radius_of_long_chains_merging_into_a_cycle(): void
    {
        $nodes = [];
        $edges = [];
        for ($i = 0; $i < 150; $i++) {
            $nodes[] = new Node('A', "a{$i}", 'a.php', $i);
            if ($i > 0) {
                $edges[] = new Edge('A::a' . ($i - 1), "A::a{$i}", "a{$i}");
            }
        }
        for ($i = 0; $i < 10; $i++) {
            $nodes[] = new Node('B', "b{$i}", 'b.php', $i);
            $edges[] = new Edge("B::b{$i}", $i === 9 ? 'A::a149' : 'B::b' . ($i + 1), 'x');
        }
        $edges[] = new Edge('A::a149', 'A::a100', 'a100');
        $metrics = new MetricsAnalyzer(new Flow($nodes, $edges));

        $this->assertSame(0, $metrics->metricsFor('A::a0')->blastRadius);
        $this->assertSame(50, $metrics->metricsFor('A::a50')->blastRadius);
        $this->assertSame(99, $metrics->metricsFor('A::a99')->blastRadius);
        $this->assertSame(159, $metrics->metricsFor('A::a100')->blastRadius);
        $this->assertSame(159, $metrics->metricsFor('A::a149')->blastRadius);
        $this->assertSame(9, $metrics->metricsFor('B::b9')->blastRadius);
    }

    public function test_blast_radius_counts_upstream_through_cycles_and_ids_without_nodes(): void
    {
        $nodes = [
            new Node('A', 'a', 'a.php', 1),
            new Node('B', 'b', 'b.php', 1),
            new Node('C', 'c', 'c.php', 1),
            new Node('D', 'd', 'd.php', 1),
            new Node('E', 'e', 'e.php', 1),
        ];
        $edges = [
            new Edge('A::a', 'B::b', 'b'),
            new Edge('B::b', 'C::c', 'c'),
            new Edge('C::c', 'B::b', 'b'),
            new Edge('C::c', 'D::d', 'd', 'method_call', Edge::INFERRED),
            new Edge('Ghost::g', 'A::a', 'a'),
            new Edge('E::e', 'E::e', 'e'),
        ];
        $metrics = new MetricsAnalyzer(new Flow($nodes, $edges));

        $radius = fn(string $id): int => $metrics->metricsFor($id)->blastRadius;

        $this->assertSame(1, $radius('A::a'));
        $this->assertSame(3, $radius('B::b'));
        $this->assertSame(3, $radius('C::c'));
        $this->assertSame(4, $radius('D::d'));
        $this->assertSame(0, $radius('E::e'));
        $this->assertSame(0, $radius('Ghost::g'));
        $this->assertSame(0, $radius('Missing::m'));
    }
}
