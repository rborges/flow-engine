<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\EventListenerEdgeResolver;
use PHPUnit\Framework\TestCase;

final class EventListenerEdgeResolverTest extends TestCase
{
    /** @param string[] $ids */
    private function nodes(array $ids): array
    {
        return array_map(static function (string $id): Node {
            [$class, $method] = explode('::', $id);

            return new Node($class, $method, '/x/' . $class . '.php', 1, 'php');
        }, $ids);
    }

    /** @param Edge[] $edges @return string[] */
    private function describe(array $edges): array
    {
        return array_map(
            static fn(Edge $e): string => sprintf('%s -> %s [%s %s %s]', $e->from(), $e->to(), $e->type(), $e->confidence(), $e->method()),
            $edges
        );
    }

    public function test_edges_are_inferred_event_listener_edges_named_after_the_event(): void
    {
        $edges = (new EventListenerEdgeResolver())->resolve([
            'a.php' => ['registrations' => [['event' => 'E', 'listener' => 'L', 'method' => null, 'kind' => 'listen', 'seq' => 0]]],
            'b.php' => ['dispatches' => [['from' => 'S::run', 'event' => 'E', 'line' => 3]]],
        ], $this->nodes(['S::run', 'L::handle']));

        self::assertSame(['S::run -> L::handle [event_listener inferred E]'], $this->describe($edges));
    }

    public function test_listeners_follow_registration_order_discovered_then_property_then_listen_call(): void
    {
        $edges = (new EventListenerEdgeResolver())->resolve([
            'a.php' => ['registrations' => [
                ['event' => 'E', 'listener' => 'ListenCall', 'method' => null, 'kind' => 'listen', 'seq' => 0],
                ['event' => 'E', 'listener' => 'FromProperty', 'method' => null, 'kind' => 'property', 'seq' => 1],
            ]],
            'b.php' => ['handlers' => [['event' => 'E', 'listener' => 'Discovered', 'method' => 'handle', 'seq' => 0]]],
            'c.php' => ['dispatches' => [['from' => 'S::run', 'event' => 'E', 'line' => 3]]],
        ], $this->nodes(['S::run', 'ListenCall::handle', 'FromProperty::handle', 'Discovered::handle']));

        self::assertSame(
            ['Discovered::handle', 'FromProperty::handle', 'ListenCall::handle'],
            array_map(static fn(Edge $e): string => $e->to(), $edges)
        );
    }

    public function test_same_listener_registered_twice_counts_once_and_class_matching_ignores_case_and_leading_backslash(): void
    {
        $edges = (new EventListenerEdgeResolver())->resolve([
            'a.php' => [
                'registrations' => [['event' => 'App\Events\Paid', 'listener' => 'L', 'method' => null, 'kind' => 'property', 'seq' => 0]],
                'handlers' => [['event' => '\app\events\paid', 'listener' => 'L', 'method' => 'handle', 'seq' => 1]],
                'dispatches' => [['from' => 'S::run', 'event' => 'app\events\PAID', 'line' => 1]],
            ],
        ], $this->nodes(['S::run', 'L::handle']));

        self::assertCount(1, $edges);
    }

    public function test_listener_falls_back_to_invoke_and_unknown_methods_make_no_edge(): void
    {
        $edges = (new EventListenerEdgeResolver())->resolve([
            'a.php' => [
                'registrations' => [
                    ['event' => 'E', 'listener' => 'Invokable', 'method' => null, 'kind' => 'listen', 'seq' => 0],
                    ['event' => 'E', 'listener' => 'Missing', 'method' => 'nope', 'kind' => 'listen', 'seq' => 1],
                    ['event' => 'E', 'listener' => 'OutsideProject', 'method' => null, 'kind' => 'listen', 'seq' => 2],
                ],
                'dispatches' => [['from' => 'S::run', 'event' => 'E', 'line' => 1]],
            ],
        ], $this->nodes(['S::run', 'Invokable::__invoke', 'Missing::other']));

        self::assertSame(['S::run -> Invokable::__invoke [event_listener inferred E]'], $this->describe($edges));
    }

    public function test_registered_event_nobody_dispatches_and_dispatch_of_unregistered_event_make_no_edge(): void
    {
        $resolver = new EventListenerEdgeResolver();
        $nodes = $this->nodes(['S::run', 'L::handle']);

        self::assertSame([], $resolver->resolve([
            'a.php' => ['registrations' => [['event' => 'E', 'listener' => 'L', 'method' => null, 'kind' => 'listen', 'seq' => 0]]],
        ], $nodes));
        self::assertSame([], $resolver->resolve([
            'a.php' => ['dispatches' => [['from' => 'S::run', 'event' => 'E', 'line' => 1]]],
        ], $nodes));
    }
}
