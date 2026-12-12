<?php

declare(strict_types=1);

namespace Tests\Infrastructure\Cache;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\UnresolvedCall;
use FlowEngine\Infrastructure\Cache\FlowSnapshotSerializer;
use PHPUnit\Framework\TestCase;

final class FlowSnapshotSerializerUnresolvedTest extends TestCase
{
    private function flow(): Flow
    {
        $a = new Node('App\A', 'a', __FILE__, 1, 'php');
        $b = new Node('App\B', 'b', __FILE__, 2, 'php');

        return new Flow(
            [$a, $b],
            [
                new Edge($a->id(), $b->id(), 'b', 'method_call', Edge::INFERRED),
                new Edge($b->id(), $a->id(), 'a'),
            ],
            null,
            [
                new UnresolvedCall($a->id(), 'send', __FILE__, 7, '$this->mailer', 'php'),
                new UnresolvedCall($a->id(), null, __FILE__, 8, '$o', 'php'),
            ]
        );
    }

    public function test_round_trip_preserves_confidence_and_unresolved_calls(): void
    {
        $serializer = new FlowSnapshotSerializer();
        $original = $this->flow();

        $restored = $serializer->toFlow(
            json_decode(json_encode($serializer->toArray($original), JSON_THROW_ON_ERROR), true)
        );

        $this->assertSame(Edge::INFERRED, $restored->edges()[0]->confidence());
        $this->assertSame(Edge::RESOLVED, $restored->edges()[1]->confidence());
        $this->assertEquals($original->unresolvedCalls(), $restored->unresolvedCalls());
    }

    public function test_payload_without_unresolved_calls_or_confidence_is_accepted(): void
    {
        $serializer = new FlowSnapshotSerializer();
        $data = $serializer->toArray($this->flow());
        unset($data['unresolvedCalls']);
        foreach ($data['edges'] as &$edge) {
            unset($edge['confidence']);
        }
        unset($edge);

        $restored = $serializer->toFlow($data);

        $this->assertSame([], $restored->unresolvedCalls());
        $this->assertSame(Edge::RESOLVED, $restored->edges()[0]->confidence());
    }

    public function test_wrong_unresolved_calls_type_is_rejected(): void
    {
        $serializer = new FlowSnapshotSerializer();
        $data = $serializer->toArray($this->flow());
        $data['unresolvedCalls'] = 'nope';

        $this->expectException(\RuntimeException::class);
        $serializer->toFlow($data);
    }

    public function test_malformed_unresolved_call_is_rejected(): void
    {
        $serializer = new FlowSnapshotSerializer();
        $data = $serializer->toArray($this->flow());
        $data['unresolvedCalls'][0]['line'] = 'x';

        $this->expectException(\RuntimeException::class);
        $serializer->toFlow($data);
    }

    public function test_invalid_edge_confidence_is_rejected(): void
    {
        $serializer = new FlowSnapshotSerializer();
        $data = $serializer->toArray($this->flow());
        $data['edges'][0]['confidence'] = 'maybe';

        $this->expectException(\RuntimeException::class);
        $serializer->toFlow($data);
    }
}
