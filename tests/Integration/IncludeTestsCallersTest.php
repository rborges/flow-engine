<?php

namespace Tests\Integration;

use FlowEngine\Bootstrap\CliAnalysisProgress;
use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

/**
 * Issue #27: `includeTests` lists callers from test code under `testCallers` of flow_impact,
 * without touching the production graph (fan-in, orphans, hotspots).
 */
final class IncludeTestsCallersTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-include-tests-' . uniqid('', true);
        mkdir($this->root . '/src/Domain', 0777, true);
        mkdir($this->root . '/src/Application', 0777, true);
        mkdir($this->root . '/tests/Domain', 0777, true);
        mkdir($this->root . '/app', 0777, true);
        mkdir($this->root . '/tests/py', 0777, true);

        file_put_contents($this->root . '/src/Domain/Order.php', <<<'PHP'
<?php

namespace App\Domain;

final class Order
{
    public function total(): int
    {
        return 10;
    }

    public function discount(): int
    {
        return 1;
    }
}
PHP);
        file_put_contents($this->root . '/src/Application/Checkout.php', <<<'PHP'
<?php

namespace App\Application;

use App\Domain\Order;

final class Checkout
{
    public function run(): int
    {
        $order = new Order();
        return $order->total();
    }
}
PHP);
        file_put_contents($this->root . '/tests/Domain/OrderTest.php', <<<'PHP'
<?php

namespace Tests\Domain;

use App\Domain\Order;

final class OrderTest
{
    public function testTotal(): void
    {
        $order = new Order();
        $order->total();
        $order->discount();
    }
}
PHP);
        file_put_contents($this->root . '/app/pricing.py', <<<'PY'
def price():
    return 1
PY);
        file_put_contents($this->root . '/tests/py/test_pricing.py', <<<'PY'
from app.pricing import price


def test_price():
    assert price() == 1
PY);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function test_with_the_option_on_a_domain_method_called_by_a_test_lists_it_under_test_callers(): void
    {
        $this->writeConfig(true);

        $payload = $this->impact('App\Domain\Order::total');

        self::assertSame(['Tests\Domain\OrderTest::testTotal'], $payload['testCallers']);
        self::assertSame(['App\Application\Checkout::run'], $payload['productionCallers']);
        self::assertSame(['App\Application\Checkout::run'], $payload['upstream']);
        self::assertSame(1, $payload['fanIn'], 'test callers do not count in fanIn');
    }

    public function test_a_method_called_only_by_a_test_keeps_no_production_caller(): void
    {
        $this->writeConfig(true);

        $payload = $this->impact('App\Domain\Order::discount');

        self::assertSame(['Tests\Domain\OrderTest::testTotal'], $payload['testCallers']);
        self::assertSame([], $payload['productionCallers']);
        self::assertSame(0, $payload['fanIn']);
    }

    public function test_python_test_callers_are_listed(): void
    {
        $this->writeConfig(true);

        $payload = $this->impact('python:app.pricing::price');

        self::assertSame(['python:tests.py.test_pricing::test_price'], $payload['testCallers']);
        self::assertSame([], $payload['productionCallers']);
    }

    public function test_with_the_option_off_the_payload_has_no_test_split(): void
    {
        $this->writeConfig(false);

        $payload = $this->impact('App\Domain\Order::total');

        self::assertArrayNotHasKey('testCallers', $payload);
        self::assertArrayNotHasKey('productionCallers', $payload);
    }

    public function test_the_production_graph_is_identical_with_the_option_absent_off_or_on(): void
    {
        $this->writeConfig(null);
        $absent = $this->graph();

        $this->writeConfig(false);
        $off = $this->graph();

        $this->writeConfig(true);
        $on = $this->graph();

        self::assertNotEmpty($absent['nodes']);
        self::assertSame($absent, $off);
        self::assertSame($absent, $on, 'test code must not enter the production graph');
    }

    public function test_the_test_graph_reports_progress_to_the_same_listener_as_the_production_graph(): void
    {
        $this->writeConfig(true);
        $container = new Container($this->root, useCache: false);
        $events = [];
        $container->onAnalysisProgress(static function (string $phase, int $done, int $total) use (&$events): void {
            $events[] = "{$phase}:{$done}/{$total}";
        });

        $container->analyzeProject()->execute();
        $production = $events;
        $events = [];
        $container->assessNodeImpact()->execute('App\Domain\Order::total');

        self::assertContains('graph:3/3', $production);
        self::assertContains('graph:5/5', $events, 'the production + tests analysis reports its own progress');
    }

    public function test_the_test_graph_reports_cli_progress(): void
    {
        $this->writeConfig(true);
        $stream = fopen('php://memory', 'w+');
        CliAnalysisProgress::enable(new CliAnalysisProgress($stream, static fn(): float => 0.0, 0.0, 0.0));
        try {
            $container = new Container($this->root, useCache: false);
            $container->analyzeProject()->execute();
            $container->assessNodeImpact()->execute('App\Domain\Order::total');
        } finally {
            CliAnalysisProgress::disable();
        }
        rewind($stream);
        $written = (string) stream_get_contents($stream);

        self::assertStringContainsString("parsed 3 files, building graph\n", $written);
        self::assertStringContainsString("parsed 5 files, building graph\n", $written);
    }

    private function writeConfig(?bool $includeTests): void
    {
        $config = [
            'version' => '1.0',
            'context' => ['type' => 'composer'],
            'scan' => ['include' => ['src', 'app'], 'exclude' => ['vendor', 'tests'], 'extensions' => ['php', 'py']],
        ];
        if ($includeTests !== null) {
            $config['includeTests'] = $includeTests;
        }
        file_put_contents($this->root . '/flow-engine.json', (string) json_encode($config));
    }

    /** @return array<string, mixed> */
    private function impact(string $nodeId): array
    {
        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();

        return $container->assessNodeImpact()->execute($nodeId)->toArray();
    }

    /** @return array{nodes: list<string>, edges: list<string>} */
    private function graph(): array
    {
        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();
        $flow = $container->getFlow();

        $nodes = array_map(static fn(Node $n): string => $n->id() . '@' . $n->file(), array_values($flow->nodes()));
        $edges = array_map(
            static fn(Edge $e): string => $e->from() . '->' . $e->to() . ':' . $e->type() . ':' . $e->confidence(),
            array_values($flow->edges())
        );
        sort($nodes);
        sort($edges);

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
