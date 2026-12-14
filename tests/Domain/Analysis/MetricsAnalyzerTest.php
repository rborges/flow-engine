<?php

namespace Tests\Domain\Analysis;

use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class MetricsAnalyzerTest extends TestCase
{
    public function test_calculates_fan_in(): void
    {
        // A → B, C → B (B tem fan-in = 2)
        $nodes = [
            new Node('A', 'method', __FILE__, 1),
            new Node('B', 'method', __FILE__, 2),
            new Node('C', 'method', __FILE__, 3),
        ];

        $edges = [
            new Edge('A::method', 'B::method', 'method'),
            new Edge('C::method', 'B::method', 'method'),
        ];

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $metrics = $analyzer->metricsFor('B::method');

        $this->assertEquals(2, $metrics->fanIn);
    }

    public function test_calculates_fan_out(): void
    {
        // A → B, A → C (A tem fan-out = 2)
        $nodes = [
            new Node('A', 'method', __FILE__, 1),
            new Node('B', 'method', __FILE__, 2),
            new Node('C', 'method', __FILE__, 3),
        ];

        $edges = [
            new Edge('A::method', 'B::method', 'method'),
            new Edge('A::method', 'C::method', 'method'),
        ];

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $metrics = $analyzer->metricsFor('A::method');

        $this->assertEquals(2, $metrics->fanOut);
    }

    public function test_identifies_hotspots(): void
    {
        // Criar um node com fan-in alto (hotspot)
        $nodes = [
            new Node('HotNode', 'method', __FILE__, 1),
        ];

        // Adicionar mais 11 nodes que chamam HotNode
        for ($i = 1; $i <= 11; $i++) {
            $nodes[] = new Node("Caller{$i}", 'method', __FILE__, $i + 1);
        }

        $edges = [];
        for ($i = 1; $i <= 11; $i++) {
            $edges[] = new Edge("Caller{$i}::method", 'HotNode::method', 'method');
        }

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $hotspots = $analyzer->hotspots();

        $this->assertCount(1, $hotspots);
        $this->assertEquals('HotNode::method', $hotspots[0]->nodeId);
        $this->assertEquals('HIGH', $hotspots[0]->riskLevel);
    }

    public function test_calculates_blast_radius(): void
    {
        // A → B → C (se C mudar, afeta B e A)
        $nodes = [
            new Node('A', 'method', __FILE__, 1),
            new Node('B', 'method', __FILE__, 2),
            new Node('C', 'method', __FILE__, 3),
        ];

        $edges = [
            new Edge('A::method', 'B::method', 'method'),
            new Edge('B::method', 'C::method', 'method'),
        ];

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $metricsC = $analyzer->metricsFor('C::method');

        // C afeta B e A (blast radius = 2)
        $this->assertEquals(2, $metricsC->blastRadius);
    }

    public function test_calculates_complexity_score(): void
    {
        $nodes = [
            new Node('Complex', 'method', __FILE__, 1),
            new Node('B', 'method', __FILE__, 2),
        ];

        // Complex tem fan-in = 1, fan-out = 1
        $edges = [
            new Edge('B::method', 'Complex::method', 'method'),
            new Edge('Complex::method', 'B::method', 'method'),
        ];

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $metrics = $analyzer->metricsFor('Complex::method');

        // Score = (fan-in * 2) + (fan-out * 3) + (blast-radius * 0.5)
        // Score = (1 * 2) + (1 * 3) + (1 * 0.5) = 5.5 = 5
        $this->assertGreaterThan(0, $metrics->complexityScore());
    }

    public function test_returns_top_coupled_methods(): void
    {
        $nodes = [];
        $edges = [];

        // Criar nodes com diferentes níveis de acoplamento
        for ($i = 1; $i <= 5; $i++) {
            $nodes[] = new Node("Node{$i}", 'method', __FILE__, $i);
        }

        // Node1 chama todos os outros (fan-out = 4)
        for ($i = 2; $i <= 5; $i++) {
            $edges[] = new Edge('Node1::method', "Node{$i}::method", 'method');
        }

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $topCoupled = $analyzer->topCoupled(3);

        $this->assertCount(3, $topCoupled);
        $this->assertEquals('Node1::method', $topCoupled[0]->nodeId);
    }

    public function test_calculates_stats(): void
    {
        $nodes = [
            new Node('A', 'method', __FILE__, 1),
            new Node('B', 'method', __FILE__, 2),
        ];

        $edges = [
            new Edge('A::method', 'B::method', 'method'),
        ];

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $stats = $analyzer->stats();

        $this->assertEquals(2, $stats['totalNodes']);
        $this->assertEquals(1, $stats['totalEdges']);
        $this->assertArrayHasKey('avgFanIn', $stats);
        $this->assertArrayHasKey('avgFanOut', $stats);
        $this->assertArrayHasKey('hotspotCount', $stats);
    }

    public function test_handles_isolated_nodes(): void
    {
        // Node sem edges
        $nodes = [new Node('Isolated', 'method', __FILE__, 1)];
        $edges = [];

        $flow = new Flow($nodes, $edges);
        $analyzer = new MetricsAnalyzer($flow);

        $metrics = $analyzer->metricsFor('Isolated::method');

        $this->assertEquals(0, $metrics->fanIn);
        $this->assertEquals(0, $metrics->fanOut);
        $this->assertEquals(0, $metrics->blastRadius);
        $this->assertEquals('LOW', $metrics->riskLevel);
    }

    public function test_complexity_score_is_null_for_languages_without_computed_complexity(): void
    {
        $nodes = [
            new Node('mod', 'a', __FILE__, 1, 'go'),
            new Node('mod', 'b', __FILE__, 2, 'go'),
            new Node('Cls', 'm', __FILE__, 3),
            new Node('mod', 'c', __FILE__, 4, 'typescript'),
            new Node('mod', 'd', __FILE__, 5, 'javascript'),
        ];
        $edges = [new Edge('go:mod::a', 'go:mod::b', 'go_call')];
        $analyzer = new MetricsAnalyzer(new Flow($nodes, $edges));

        $go = $analyzer->metricsFor('go:mod::a');
        $this->assertNull($go->complexityScore());
        $this->assertNull($go->toArray()['complexityScore']);
        $this->assertSame(1, $go->fanOut, 'coupling metrics are still reported');
        $this->assertNotNull($analyzer->metricsFor('Cls::m')->complexityScore());
        $this->assertNotNull($analyzer->metricsFor('typescript:mod::c')->complexityScore());
        $this->assertNotNull($analyzer->metricsFor('javascript:mod::d')->complexityScore());
    }

    /**
     * Entidade imutável: o wither repassa cada campo ao construtor (fan-out = aridade),
     * e um normalizador compartilhado com fan-in alto (issue #49).
     */
    private function witherAndSharedFlow(): Flow
    {
        $cls = 'App\\Domain\\Product';
        $nodes = [
            new Node($cls, '__construct', __FILE__, 1),
            new Node($cls, 'withPrice', __FILE__, 2),
            new Node('App\\Support\\TextNormalizer', 'normalize', __FILE__, 3),
        ];
        $edges = [new Edge($cls . '::withPrice', 'App\\Domain\\self::__construct', 'new', 'direct_instantiation')];
        for ($i = 1; $i <= 40; $i++) {
            $edges[] = new Edge($cls . '::withPrice', $cls . '::$field' . $i, '$field' . $i, 'property_access');
        }
        for ($i = 1; $i <= 12; $i++) {
            $nodes[] = new Node('App\\Domain\\Caller' . $i, 'run', __FILE__, 10 + $i);
            $edges[] = new Edge('App\\Domain\\Caller' . $i . '::run', 'App\\Support\\TextNormalizer::normalize', 'normalize');
        }

        return new Flow($nodes, $edges);
    }

    public function test_immutable_copy_hotspots_rank_after_real_shared_points(): void
    {
        $analyzer = new MetricsAnalyzer($this->witherAndSharedFlow());

        $hotspots = $analyzer->hotspots();
        $ids = array_map(fn($m) => $m->nodeId, $hotspots);

        $this->assertSame(
            ['App\\Support\\TextNormalizer::normalize', 'App\\Domain\\Product::withPrice'],
            $ids,
            'the wither stays a hotspot but ranks after the shared node'
        );
        $this->assertFalse($hotspots[0]->immutableCopy);
        $this->assertTrue($hotspots[1]->immutableCopy);
        $this->assertSame(2, $analyzer->stats()['hotspotCount'], 'withers still count as hotspots');
    }

    public function test_immutable_copy_flag_is_serialized(): void
    {
        $analyzer = new MetricsAnalyzer($this->witherAndSharedFlow());

        $this->assertTrue($analyzer->metricsFor('App\\Domain\\Product::withPrice')->toArray()['immutableCopy']);
        $this->assertFalse($analyzer->metricsFor('App\\Support\\TextNormalizer::normalize')->toArray()['immutableCopy']);
    }

    public function test_hotspot_ties_on_capped_score_break_by_blast_radius_then_fan_in(): void
    {
        // Os dois batem no teto 100 do complexityScore; o desempate é blast radius.
        $nodes = [new Node('Wide', 'm', __FILE__, 1), new Node('Shared', 'm', __FILE__, 2)];
        $edges = [];
        for ($i = 1; $i <= 40; $i++) {
            $nodes[] = new Node('Dep' . $i, 'm', __FILE__, 10 + $i);
            $edges[] = new Edge('Wide::m', 'Dep' . $i . '::m', 'm');
        }
        for ($i = 1; $i <= 40; $i++) {
            $nodes[] = new Node('Caller' . $i, 'm', __FILE__, 100 + $i);
            $edges[] = new Edge('Caller' . $i . '::m', 'Shared::m', 'm');
        }

        $hotspots = (new MetricsAnalyzer(new Flow($nodes, $edges)))->hotspots();

        $this->assertSame(100, $hotspots[0]->complexityScore());
        $this->assertSame(100, $hotspots[1]->complexityScore());
        $this->assertSame(['Shared::m', 'Wide::m'], [$hotspots[0]->nodeId, $hotspots[1]->nodeId]);
    }

    public function test_via_interface_edges_count_in_neither_fan_in_nor_fan_out(): void
    {
        // The call on the interface counts once; the implementations it may reach are evidence only.
        $nodes = [
            new Node('A', 'method', __FILE__, 1),
            new Node('I', 'method', __FILE__, 2, 'php', ['isInterface' => true]),
            new Node('Impl1', 'method', __FILE__, 3),
            new Node('Impl2', 'method', __FILE__, 4),
        ];

        $edges = [
            new Edge('A::method', 'I::method', 'method'),
            new Edge('A::method', 'Impl1::method', 'method', Edge::VIA_INTERFACE, Edge::INFERRED),
            new Edge('A::method', 'Impl2::method', 'method', Edge::VIA_INTERFACE, Edge::INFERRED),
        ];

        $analyzer = new MetricsAnalyzer(new Flow($nodes, $edges));

        $this->assertSame(1, $analyzer->metricsFor('A::method')->fanOut);
        $this->assertSame(0, $analyzer->metricsFor('Impl1::method')->fanIn);
    }

    public function test_blast_radius_follows_via_interface_edges(): void
    {
        // Changing an implementation may affect whoever calls through the interface.
        $nodes = [
            new Node('A', 'method', __FILE__, 1),
            new Node('I', 'method', __FILE__, 2, 'php', ['isInterface' => true]),
            new Node('Impl', 'method', __FILE__, 3),
        ];

        $edges = [
            new Edge('A::method', 'I::method', 'method'),
            new Edge('A::method', 'Impl::method', 'method', Edge::VIA_INTERFACE, Edge::INFERRED),
        ];

        $analyzer = new MetricsAnalyzer(new Flow($nodes, $edges));

        $this->assertSame(0, $analyzer->metricsFor('Impl::method')->fanIn);
        $this->assertSame(1, $analyzer->metricsFor('Impl::method')->blastRadius);
    }
}
