<?php

declare(strict_types=1);

namespace Tests\Domain\Flow;

use FlowEngine\Domain\Flow\Edge;
use PHPUnit\Framework\TestCase;

final class EdgeConfidenceTest extends TestCase
{
    public function test_default_confidence_is_resolved(): void
    {
        $edge = new Edge('A::a', 'B::b', 'b');

        $this->assertSame(Edge::RESOLVED, $edge->confidence());
        $this->assertFalse($edge->isInferred());
    }

    public function test_inferred_confidence(): void
    {
        $edge = new Edge('A::a', 'B::b', 'b', 'method_call', Edge::INFERRED);

        $this->assertSame('inferred', $edge->confidence());
        $this->assertTrue($edge->isInferred());
    }

    public function test_with_endpoints_preserves_method_type_and_confidence(): void
    {
        $edge = new Edge('A::a', 'B::b', 'b', 'via_interface', Edge::INFERRED);

        $copy = $edge->withEndpoints('C::c', 'D::d');

        $this->assertSame('C::c', $copy->from());
        $this->assertSame('D::d', $copy->to());
        $this->assertSame('b', $copy->method());
        $this->assertSame('via_interface', $copy->type());
        $this->assertSame(Edge::INFERRED, $copy->confidence());
        $this->assertSame('A::a', $edge->from(), 'original must stay immutable');
    }

    public function test_invalid_confidence_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Edge('A::a', 'B::b', 'b', 'method_call', 'maybe');
    }
}
