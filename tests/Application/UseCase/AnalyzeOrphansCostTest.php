<?php

namespace Tests\Application\UseCase;

use FlowEngine\Application\UseCase\AnalyzeOrphans;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Analysis\NodeMetrics;
use FlowEngine\Domain\Contracts\Flow as FlowContract;
use FlowEngine\Domain\Contracts\FlowRepository;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\FlowQuery;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\SymbolIndex;
use FlowEngine\Domain\Flow\UnresolvedCall;
use PHPUnit\Framework\TestCase;

/**
 * Issue #32: orphans e metrics varriam todas as arestas a cada nó visitado no blast radius.
 * O relatório fica fixado num arquivo e o número de varreduras não pode crescer com o grafo.
 */
final class AnalyzeOrphansCostTest extends TestCase
{
    private const GOLDEN = __DIR__ . '/../../fixtures/orphans-golden/report.json';

    public function test_orphan_report_and_metrics_match_the_pinned_output(): void
    {
        $this->assertSame(
            json_decode((string) file_get_contents(self::GOLDEN), true),
            json_decode(json_encode(self::payload(self::graph(6)), JSON_THROW_ON_ERROR), true)
        );
    }

    public function test_edge_scans_do_not_grow_with_the_graph(): void
    {
        $small = new CountingFlow(self::graph(5));
        $large = new CountingFlow(self::graph(20));

        $this->runAll($small);
        $this->runAll($large);

        $this->assertSame($small->edgeScans, $large->edgeScans);
    }

    private function runAll(FlowContract $flow): void
    {
        $repository = $this->createStub(FlowRepository::class);
        $repository->method('getFlow')->willReturn($flow);
        (new AnalyzeOrphans($repository))->execute();

        $metrics = new MetricsAnalyzer($flow);
        $metrics->stats();
        $metrics->topCoupled();
    }

    /** @return array<string, mixed> */
    public static function payload(FlowContract $flow): array
    {
        $repository = new class ($flow) implements FlowRepository {
            public function __construct(private FlowContract $flow)
            {
            }

            public function analyze(): void
            {
            }

            public function getNodes(): array
            {
                return $this->flow->nodes();
            }

            public function getNode(string $id): Node
            {
                return $this->flow->node($id) ?? throw new \RuntimeException($id);
            }

            public function findNode(string $id): ?Node
            {
                return $this->flow->node($id);
            }

            public function getFlow(): FlowContract
            {
                return $this->flow;
            }
        };

        $metrics = new MetricsAnalyzer($flow);
        $row = static fn(NodeMetrics $m): array => [$m->nodeId, $m->fanIn, $m->fanOut, $m->blastRadius, $m->riskLevel];

        return [
            'orphans' => (new AnalyzeOrphans($repository))->execute()->toArray(),
            'stats' => $metrics->stats(),
            'hotspots' => array_map($row, $metrics->hotspots()),
            'topCoupled' => array_map($row, $metrics->topCoupled(15)),
            'nodes' => array_map(fn(Node $n): array => $row($metrics->metricsFor($n->id())), $flow->nodes()),
        ];
    }

    /** Grafo determinístico com ciclo longo, arestas inferred, interface e chamadas não resolvidas. */
    public static function graph(int $size): Flow
    {
        $nodes = [];
        $edges = [];
        $unresolved = [];

        $nodes[] = new Node('App\\Support\\Clock', 'now', 'k.php', 1);

        for ($i = 0; $i < $size; $i++) {
            $controller = "App\\Http\\Order{$i}Controller";
            $service = "App\\Service\\Billing{$i}";
            $repo = "App\\Repo\\Ledger{$i}";
            $next = 'App\\Service\\Billing' . (($i + 1) % $size);

            $nodes[] = new Node($controller, 'index', 'c.php', $i);
            $nodes[] = new Node($service, 'run', 's.php', $i);
            $nodes[] = new Node($service, 'compute', 's.php', $i + 100);
            $nodes[] = new Node($service, 'stale', 's.php', $i + 200);
            $nodes[] = new Node($repo, 'find', 'r.php', $i);
            $nodes[] = new Node($repo, 'archive', 'r.php', $i + 100);
            $nodes[] = new Node($repo, '__construct', 'r.php', $i + 200);

            $edges[] = new Edge("{$controller}::index", "{$service}::run", 'run');
            $edges[] = new Edge("{$service}::run", "{$service}::compute", 'compute');
            $edges[] = new Edge("{$service}::compute", "{$repo}::find", 'find');
            $edges[] = new Edge("{$service}::stale", "{$repo}::find", 'find');
            $edges[] = new Edge("{$service}::run", "{$service}::compute", 'compute');
            $edges[] = new Edge("{$service}::run", 'App\\Support\\Clock::now', 'now');
            $edges[] = new Edge("{$service}::compute", 'App\\Support\\Clock::now', 'now');
            if ($i % 2 === 0) {
                $edges[] = new Edge("{$repo}::find", "{$next}::run", 'run');
                $edges[] = new Edge("{$service}::compute", "{$repo}::archive", 'archive', 'method_call', Edge::INFERRED);
            }
            if ($i % 3 === 0) {
                $edges[] = new Edge("{$repo}::__construct", 'App\\Contract\\LedgerRepository::__interface', '__interface', 'interface_implementation');
            }
            if ($i % 4 === 1) {
                $unresolved[] = new UnresolvedCall("{$service}::run", 'archive', 's.php', $i, '$repo', 'php');
            }
        }

        return new Flow($nodes, $edges, null, $unresolved);
    }
}

/** Conta quantas vezes a lista inteira de arestas é pedida. */
final class CountingFlow implements FlowContract
{
    public int $edgeScans = 0;

    public function __construct(private Flow $inner)
    {
    }

    public function nodes(): array
    {
        return $this->inner->nodes();
    }

    public function edges(): array
    {
        $this->edgeScans++;

        return $this->inner->edges();
    }

    public function node(string $id): ?Node
    {
        return $this->inner->node($id);
    }

    public function query(): FlowQuery
    {
        return $this->inner->query();
    }

    public function nodeCount(): int
    {
        return $this->inner->nodeCount();
    }

    public function edgeCount(): int
    {
        return $this->inner->edgeCount();
    }

    public function symbols(): SymbolIndex
    {
        return $this->inner->symbols();
    }

    public function unresolvedCalls(): array
    {
        return $this->inner->unresolvedCalls();
    }

    public function unresolvedCallsByMethod(string $method): array
    {
        return $this->inner->unresolvedCallsByMethod($method);
    }
}
