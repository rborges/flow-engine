<?php

namespace Tests\Application\MCP;

use FlowEngine\Application\MCP\Tool\MinimalContextMarkdown;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class MinimalContextMarkdownTest extends TestCase
{
    public function test_via_interface_edges_count_neither_as_fan_out_nor_as_external_dependency(): void
    {
        $flow = new Flow(
            [
                new Node('App\Service\OrderService', 'place', '/app/OrderService.php', 1),
                new Node('App\Service\PaymentGateway', 'charge', '/app/PaymentGateway.php', 1),
                new Node('App\Infra\StripeGateway', 'charge', '/app/StripeGateway.php', 1),
            ],
            [
                new Edge('App\Service\OrderService::place', 'App\Service\PaymentGateway::charge', 'charge'),
                new Edge('App\Service\OrderService::place', 'App\Infra\StripeGateway::charge', 'charge', Edge::VIA_INTERFACE, Edge::INFERRED),
            ]
        );

        $markdown = (new MinimalContextMarkdown())->build($flow, null, 'App\Service');

        $this->assertStringContainsString('`App\Service\OrderService::place` (fan-in: 0, fan-out: 1)', $markdown);
        $this->assertStringNotContainsString('StripeGateway', $markdown);
    }
}
