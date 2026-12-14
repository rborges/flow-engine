<?php

declare(strict_types=1);

namespace Tests\Application\ProjectMap;

use FlowEngine\Application\ProjectMap\ProjectLookupBuilder;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class ProjectLookupNodeTest extends TestCase
{
    public function test_class_id_error_explains_node_expects_method_and_lists_methods(): void
    {
        $f = __FILE__;
        $flow = new Flow([
            new Node('App\\Billing\\StartTrial', 'execute', $f, 1),
            new Node('App\\Billing\\StartTrial', 'handle', $f, 9),
            new Node('App\\Other', 'run', $f, 20),
        ], []);

        try {
            (new ProjectLookupBuilder())->lookupProject('/tmp', $flow, 'node', 'App\\Billing\\StartTrial', 'context', 1);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown node target: App\\Billing\\StartTrial', $e->getMessage());
            $this->assertStringContainsString('Class::method', $e->getMessage());
            $this->assertStringContainsString('App\\Billing\\StartTrial::execute', $e->getMessage());
            $this->assertStringContainsString('App\\Billing\\StartTrial::handle', $e->getMessage());
            $this->assertStringNotContainsString('App\\Other::run', $e->getMessage());
        }
    }

    public function test_diagram_format_gives_same_hint(): void
    {
        $flow = new Flow([new Node('App\\A', 'm', __FILE__, 1)], []);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('App\\A::m');
        (new ProjectLookupBuilder())->lookupProject('/tmp', $flow, 'node', 'App\\A', 'diagram', 1);
    }

    public function test_flow_node_lookup_keeps_first_node_on_duplicate_ids(): void
    {
        $first = new Node('App\\A', 'm', __FILE__, 1);
        $second = new Node('App\\A', 'm', __FILE__, 99);
        $flow = new Flow([$first, $second], []);

        $this->assertSame($first, $flow->node('App\\A::m'));
        $this->assertNull($flow->node('App\\A::missing'));
    }

    /**
     * Regression: a one-hop lookup on a method of a large graph never answered
     * (Flow::node() was linear and relatedAreasForNodes called it twice per edge).
     */
    public function test_node_lookup_on_large_graph_is_bounded_by_edges_not_edges_times_nodes(): void
    {
        $f = __FILE__;
        $nodes = [];
        $edges = [];
        $classes = 600;
        $methods = 20;
        for ($c = 0; $c < $classes; $c++) {
            for ($m = 0; $m < $methods; $m++) {
                $nodes[] = new Node("App\\Mod{$c}\\Svc{$c}", "m{$m}", $f, $m + 1);
            }
        }
        $total = count($nodes);
        for ($i = 0; $i < $total; $i++) {
            for ($k = 1; $k <= 6; $k++) {
                $to = ($i * 7 + $k * 131) % $total;
                $edges[] = new Edge($nodes[$i]->id(), $nodes[$to]->id(), 'm', 'method_call');
            }
        }
        $flow = new Flow($nodes, $edges);

        $start = microtime(true);
        $dto = (new ProjectLookupBuilder())->lookupProject('/tmp', $flow, 'node', 'App\\Mod1\\Svc1::m1', 'context', 2);
        $elapsed = microtime(true) - $start;

        $this->assertNotEmpty($dto->directDependencies);
        $this->assertLessThan(5.0, $elapsed, 'node lookup must not scale as edges x nodes');
    }
}
