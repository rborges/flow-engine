<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\PolymorphicCallEdgeResolver;
use PHPUnit\Framework\TestCase;

final class PolymorphicCallEdgeResolverTest extends TestCase
{
    private function node(string $id, array $metadata = []): Node
    {
        [$class, $method] = explode('::', $id);

        return new Node($class, $method, '/x/' . $class . '.php', 1, 'php', $metadata !== [] ? $metadata : null);
    }

    private function implementsEdge(string $class, string $interface): Edge
    {
        return new Edge($class . '::__construct', $interface . '::__interface', 'implements', 'interface_implementation');
    }

    private function extendsEdge(string $child, string $parent): Edge
    {
        return new Edge($child . '::__construct', $parent . '::__parent', 'extends', 'inherits');
    }

    /** @param Edge[] $edges @return string[] */
    private function describe(array $edges): array
    {
        $described = array_map(
            static fn(Edge $e): string => sprintf('%s -> %s [%s %s %s %s]', $e->from(), $e->to(), $e->type(), $e->confidence(), $e->method(), $e->line() ?? '-'),
            $edges
        );
        sort($described);

        return $described;
    }

    public function test_call_on_interface_method_reaches_each_implementation_as_inferred_via_interface_edge(): void
    {
        $nodes = [
            $this->node('App\Channel::deliver', ['isInterface' => true]),
            $this->node('App\Sms::deliver'),
            $this->node('App\Push::deliver'),
            $this->node('App\Caller::run'),
        ];
        $edges = [
            $this->implementsEdge('App\Sms', 'App\Channel'),
            $this->implementsEdge('App\Push', 'App\Channel'),
            new Edge('App\Caller::run', 'App\Channel::deliver', 'deliver', 'method_call', Edge::RESOLVED, 12),
        ];

        self::assertSame([
            'App\Caller::run -> App\Push::deliver [via_interface inferred deliver 12]',
            'App\Caller::run -> App\Sms::deliver [via_interface inferred deliver 12]',
        ], $this->describe((new PolymorphicCallEdgeResolver())->resolve($nodes, $edges)));
    }

    public function test_abstract_method_reaches_overrides_through_the_whole_hierarchy(): void
    {
        $nodes = [
            $this->node('App\Iface::m', ['isInterface' => true]),
            $this->node('App\Base::m', ['isAbstract' => true]),
            $this->node('App\Leaf::m'),
            $this->node('App\Caller::viaIface'),
            $this->node('App\Base::template'),
        ];
        $edges = [
            $this->implementsEdge('App\Base', 'App\Iface'),
            $this->extendsEdge('App\Middle', 'App\Base'),
            $this->extendsEdge('App\Leaf', 'App\Middle'),
            new Edge('App\Caller::viaIface', 'App\Iface::m', 'm'),
            new Edge('App\Base::template', 'App\Base::m', 'm'),
        ];

        // Base::m is abstract: an implementation of Iface::m, but not a body that runs.
        self::assertSame([
            'App\Base::template -> App\Leaf::m [via_interface inferred m -]',
            'App\Caller::viaIface -> App\Leaf::m [via_interface inferred m -]',
        ], $this->describe((new PolymorphicCallEdgeResolver())->resolve($nodes, $edges)));
    }

    public function test_call_on_concrete_method_does_not_fan_out_to_overrides(): void
    {
        $nodes = [
            $this->node('App\Exporter::export'),
            $this->node('App\Csv::export'),
            $this->node('App\Caller::run'),
        ];
        $edges = [
            $this->extendsEdge('App\Csv', 'App\Exporter'),
            new Edge('App\Caller::run', 'App\Exporter::export', 'export'),
        ];

        self::assertSame([], (new PolymorphicCallEdgeResolver())->resolve($nodes, $edges));
    }

    public function test_structural_edges_and_existing_caller_pairs_do_not_fan_out(): void
    {
        $nodes = [
            $this->node('App\Channel::deliver', ['isInterface' => true]),
            $this->node('App\Sms::deliver'),
            $this->node('App\Caller::run'),
            $this->node('App\Other::run'),
        ];
        $edges = [
            $this->implementsEdge('App\Sms', 'App\Channel'),
            new Edge('App\Caller::run', 'App\Channel::deliver', 'deliver'),
            new Edge('App\Caller::run', 'App\Sms::deliver', 'deliver'),
            new Edge('App\Other::run', 'App\Channel::deliver', 'deliver', 'property_access'),
        ];

        self::assertSame([], (new PolymorphicCallEdgeResolver())->resolve($nodes, $edges));
    }

    public function test_target_matching_ignores_case_and_each_pair_is_emitted_once(): void
    {
        $nodes = [
            $this->node('App\Channel::deliver', ['isInterface' => true]),
            $this->node('App\Sms::deliver'),
            $this->node('App\Caller::run'),
        ];
        $edges = [
            $this->implementsEdge('App\Sms', 'app\channel'),
            new Edge('App\Caller::run', 'app\CHANNEL::deliver', 'deliver', 'method_call', Edge::RESOLVED, 3),
            new Edge('App\Caller::run', 'App\Channel::deliver', 'deliver', 'via_callable', Edge::RESOLVED, 4),
        ];

        self::assertSame(
            ['App\Caller::run -> App\Sms::deliver [via_interface inferred deliver 3]'],
            $this->describe((new PolymorphicCallEdgeResolver())->resolve($nodes, $edges))
        );
    }
}
