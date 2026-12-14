<?php

namespace Tests\Domain\Analysis;

use FlowEngine\Domain\Analysis\SolidAnalyzer;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class SolidAnalyzerTest extends TestCase
{
    public function test_srp_does_not_count_implementations_reached_through_an_interface(): void
    {
        $nodes = [
            new Node('App\Application\OrderService', 'place', __FILE__, 1),
            new Node('App\Domain\PaymentGatewayInterface', 'charge', __FILE__, 2),
        ];
        $edges = [new Edge('App\Application\OrderService::place', 'App\Domain\PaymentGatewayInterface::charge', 'charge')];
        for ($i = 1; $i <= 9; $i++) {
            $nodes[] = new Node("App\Infrastructure\Gateway{$i}", 'charge', __FILE__, 10 + $i);
            $edges[] = new Edge(
                'App\Application\OrderService::place',
                "App\Infrastructure\Gateway{$i}::charge",
                'charge',
                Edge::VIA_INTERFACE,
                Edge::INFERRED
            );
        }

        $this->assertSame([], (new SolidAnalyzer(new Flow($nodes, $edges)))->detectSrpViolations());
    }

    public function test_srp_still_counts_direct_dependencies(): void
    {
        $nodes = [new Node('App\Application\OrderService', 'place', __FILE__, 1)];
        $edges = [];
        for ($i = 1; $i <= 9; $i++) {
            $nodes[] = new Node("App\Infrastructure\Gateway{$i}", 'charge', __FILE__, 10 + $i);
            $edges[] = new Edge('App\Application\OrderService::place', "App\Infrastructure\Gateway{$i}::charge", 'charge');
        }

        $violations = (new SolidAnalyzer(new Flow($nodes, $edges)))->detectSrpViolations();

        $this->assertSame(['App\Application\OrderService' => 9], array_column($violations, 'fanOut', 'class'));
    }
}
