<?php

namespace Tests\Integration;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Flow\Edge;
use PHPUnit\Framework\TestCase;

/**
 * Issue #43: TypeScript inherited methods resolve to the base class, interface-typed receivers
 * reach the implementations as `via_interface` inferred edges (same semantics as PHP).
 */
final class TypeScriptInheritanceFlowTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/recall/typescript-plain';

    private string $root;
    private string $originalState;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-ts-inheritance-' . uniqid('', true);
        $this->copy(self::FIXTURE, $this->root);
        $this->originalState = getenv('FLOW_ENGINE_STATE_DIR') ?: '';
        putenv('FLOW_ENGINE_STATE_DIR=' . $this->root . '/.state');
    }

    protected function tearDown(): void
    {
        putenv($this->originalState === '' ? 'FLOW_ENGINE_STATE_DIR' : 'FLOW_ENGINE_STATE_DIR=' . $this->originalState);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_interface_receiver_reaches_each_implementation_as_via_interface_inferred_edge(): void
    {
        $edges = $this->edgesFrom($this->analyze(true), 'typescript:src.alert.AlertService::raise');

        self::assertSame(
            [
                'typescript:src.notify.channels.EmailNotifier::notify' => ['via_interface', Edge::INFERRED],
                'typescript:src.notify.channels.HtmlEmailNotifier::notify' => ['via_interface', Edge::INFERRED],
                'typescript:src.notify.channels.PagerNotifier::notify' => ['via_interface', Edge::INFERRED],
            ],
            $edges
        );
    }

    public function test_inherited_method_is_a_resolved_edge_to_the_base_class_method(): void
    {
        $edges = $this->edgesFrom($this->analyze(true), 'typescript:src.repo.user%2Erepo.AuditRepo::audit');

        self::assertSame(Edge::RESOLVED, $edges['typescript:src.repo.base.BaseRepo::save'][1] ?? null);
        self::assertSame(Edge::RESOLVED, $edges['typescript:src.repo.user%2Erepo.UserRepo::store'][1] ?? null);
    }

    public function test_concrete_receiver_stays_resolved_without_fan_out(): void
    {
        $edges = $this->edgesFrom($this->analyze(true), 'typescript:src.notify.channels::direct');

        self::assertSame(
            ['typescript:src.notify.channels.EmailNotifier::notify' => [$edges['typescript:src.notify.channels.EmailNotifier::notify'][0] ?? '', Edge::RESOLVED]],
            $edges
        );
    }

    public function test_impact_counts_interface_callers_as_inferred_not_in_fan_in(): void
    {
        $container = $this->analyze(true);

        $impact = $container->assessNodeImpact()->execute('typescript:src.notify.channels.PagerNotifier::notify')->toArray();

        self::assertSame(0, $impact['fanIn']);
        self::assertTrue($impact['fanInIsLowerBound']);
        self::assertEqualsCanonicalizing(
            ['typescript:src.alert.AlertService::raise', 'typescript:src.notify.notifier::broadcast'],
            $impact['inferredCallers']
        );
    }

    public function test_edges_survive_a_second_analysis_from_the_per_file_cache(): void
    {
        $this->analyze(true);
        $edges = $this->edgesFrom($this->analyze(true), 'typescript:src.alert.AlertService::raise');

        self::assertCount(3, $edges);
    }

    private function analyze(bool $useCache): Container
    {
        $container = new Container($this->root, false, $useCache);
        $container->analyzeProject()->execute();

        return $container;
    }

    /**
     * @return array<string, array{0: string, 1: string}> target => [type, confidence], sorted by target
     */
    private function edgesFrom(Container $container, string $from): array
    {
        $edges = [];
        foreach ($container->getFlow()->edges() as $edge) {
            if ($edge->from() === $from) {
                $edges[$edge->to()] = [$edge->type(), $edge->confidence()];
            }
        }
        ksort($edges);

        return $edges;
    }

    private function copy(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
            if ($item->isDir()) {
                @mkdir($target, 0777, true);
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }
}
