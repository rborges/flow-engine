<?php

namespace Tests\Integration;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use FlowEngine\Infrastructure\Analyzer\FileParser;
use FlowEngine\Infrastructure\Analyzer\FlowBuilder;
use FlowEngine\Infrastructure\Analyzer\ProjectScanner;
use FlowEngine\Infrastructure\Cache\PerFileCache;
use FlowEngine\Infrastructure\Repository\AstFlowRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AlwaysPublicVisibilityPolicy;
use Tests\Support\TestProjectContext;

/**
 * T51 / CA5: event dispatch -> listener edges, across files and across cached analyses.
 */
final class EventListenerFlowTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/recall/php-laravel';

    private string $root;
    private string $originalState;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-events-' . uniqid('', true);
        $this->copy(self::FIXTURE, $this->root);
        $this->originalState = getenv('FLOW_ENGINE_STATE_DIR') ?: '';
        putenv('FLOW_ENGINE_STATE_DIR=' . $this->root . '/.state');
    }

    protected function tearDown(): void
    {
        putenv($this->originalState === '' ? 'FLOW_ENGINE_STATE_DIR' : 'FLOW_ENGINE_STATE_DIR=' . $this->originalState);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_flow_impact_of_a_listener_lists_the_dispatch_site_as_inferred_and_its_sibling_listeners(): void
    {
        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();

        $impact = $container->assessNodeImpact()->execute('App\Listeners\SendReceipt::handle')->toArray();

        self::assertSame(['App\Services\OrderService::pay'], $impact['inferredCallers']);
        self::assertTrue($impact['fanInIsLowerBound']);
        self::assertSame(0, $impact['fanIn']);
        self::assertSame([], $impact['upstream']);

        self::assertCount(1, $impact['siblingListeners']);
        $group = $impact['siblingListeners'][0];
        self::assertSame('App\Events\OrderPaid', $group['event']);
        // Registration order: discovered by parameter type (file order), then `$listen`.
        self::assertSame(1, $group['order']);
        self::assertSame(
            [
                ['nodeId' => 'App\Listeners\UpdateLedger::handle', 'order' => 2],
                ['nodeId' => 'App\Listeners\NotifyWarehouse::handle', 'order' => 3],
            ],
            $group['listeners']
        );
    }

    public function test_siblings_are_absent_from_the_payload_of_a_node_that_is_not_a_listener(): void
    {
        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();

        $impact = $container->assessNodeImpact()->execute('App\Services\Builder::build')->toArray();

        self::assertArrayNotHasKey('siblingListeners', $impact);
    }

    public function test_each_registration_form_and_dispatch_form_produces_its_edge(): void
    {
        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();

        $edges = [];
        foreach ($container->getFlow()->edges() as $edge) {
            if ($edge->type() === 'event_listener') {
                $edges[] = sprintf('%s -> %s (%s, %s)', $edge->from(), $edge->to(), $edge->method(), $edge->confidence());
            }
        }
        sort($edges);

        self::assertSame([
            'App\Services\OrderService::cancel -> App\Listeners\RefundPayment::handle (App\Events\OrderCancelled, inferred)',
            'App\Services\OrderService::pay -> App\Listeners\NotifyWarehouse::handle (App\Events\OrderPaid, inferred)',
            'App\Services\OrderService::pay -> App\Listeners\SendReceipt::handle (App\Events\OrderPaid, inferred)',
            'App\Services\OrderService::pay -> App\Listeners\UpdateLedger::handle (App\Events\OrderPaid, inferred)',
            'App\Services\OrderService::ship -> App\Listeners\TrackShipment::onShipped (App\Events\OrderShipped, inferred)',
        ], $edges);
    }

    public function test_edges_survive_a_warm_per_file_cache_and_follow_changes_of_the_registering_file(): void
    {
        $parsed = [];
        $repository = function () use (&$parsed): AstFlowRepository {
            return $this->repository($parsed);
        };

        $first = $repository();
        self::assertSame(5, $this->eventEdgeCount($first));
        $parsedAfterFirst = count($parsed);
        self::assertGreaterThan(5, $parsedAfterFirst);

        // Only the dispatching file changes: the others come from the per-file cache, the edges stay.
        $service = $this->appFile('Services/OrderService.php');
        file_put_contents($service, str_replace('public function pay(): void', "// touched\n    public function pay(): void", (string) file_get_contents($service)));
        $parsed = [];
        $second = $repository();

        self::assertSame([$service], $parsed, 'Only the changed file may be parsed again');
        self::assertSame(5, $this->eventEdgeCount($second));

        // Only the registering file changes: the unchanged dispatch site must lose that listener.
        $provider = $this->appFile('Providers/EventServiceProvider.php');
        file_put_contents($provider, str_replace("            NotifyWarehouse::class,\n", '', (string) file_get_contents($provider)));
        $parsed = [];
        $third = $repository();

        self::assertSame([$provider], $parsed);
        self::assertSame(4, $this->eventEdgeCount($third));
        foreach ($third->getFlow()->edges() as $edge) {
            self::assertNotSame('App\Listeners\NotifyWarehouse::handle', $edge->to());
        }
    }

    /** @param string[] $parsed filled with the files the parser was asked for */
    private function repository(array &$parsed): AstFlowRepository
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        $scanner = $this->createStub(ProjectScanner::class);
        $scanner->method('scan')->willReturn($files);

        $inner = new AstParser(new DefaultNodeFactory(), $this->root);
        $recording = new class($inner, $parsed) implements FileParser {
            /** @param string[] $parsed */
            public function __construct(private AstParser $inner, private array &$parsed)
            {
            }

            public function parse(string $file): array
            {
                $this->parsed[] = $file;

                return $this->inner->parse($file);
            }
        };

        $context = new TestProjectContext($this->root);
        $repository = new AstFlowRepository(
            $scanner,
            $recording,
            new FlowBuilder(new AlwaysPublicVisibilityPolicy()),
            $context,
            perFileCache: new PerFileCache($context),
        );
        $repository->analyze();

        return $repository;
    }

    /** Built like the RecursiveDirectoryIterator in repository() names it: native separator below app/. */
    private function appFile(string $relative): string
    {
        return $this->root . '/app' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function eventEdgeCount(AstFlowRepository $repository): int
    {
        return count(array_filter(
            $repository->getFlow()->edges(),
            static fn(Edge $edge): bool => $edge->type() === 'event_listener'
        ));
    }

    private function copy(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $entry) {
            is_dir($from . '/' . $entry)
                ? $this->copy($from . '/' . $entry, $to . '/' . $entry)
                : copy($from . '/' . $entry, $to . '/' . $entry);
        }
    }
}
