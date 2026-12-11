<?php

declare(strict_types=1);

namespace Tests\Domain\Flow;

use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\UnresolvedCall;
use PHPUnit\Framework\TestCase;

final class UnresolvedCallTest extends TestCase
{
    public function test_array_round_trip(): void
    {
        $call = new UnresolvedCall('App\Job::handle', 'send', '/app/Job.php', 12, '$m', 'php');

        $this->assertEquals($call, UnresolvedCall::fromArray($call->toArray()));
    }

    public function test_dynamic_method_round_trip_keeps_null(): void
    {
        $call = new UnresolvedCall('App\Job::handle', null, '/app/Job.php', null, '$o', 'php');

        $restored = UnresolvedCall::fromArray($call->toArray());

        $this->assertNull($restored->method);
        $this->assertNull($restored->line);
    }

    public function test_flow_indexes_unresolved_calls_by_method_case_insensitively(): void
    {
        $send = new UnresolvedCall('A::a', 'Send', '/a.php', 1, '$m', 'php');
        $dynamic = new UnresolvedCall('A::a', null, '/a.php', 2, '$o', 'php');
        $flow = new Flow([], [], null, [$send, $dynamic]);

        $this->assertSame([$send], $flow->unresolvedCallsByMethod('send'));
        $this->assertSame([], $flow->unresolvedCallsByMethod('other'));
        $this->assertCount(2, $flow->unresolvedCalls());
    }

    public function test_flow_without_unresolved_calls_defaults_to_empty(): void
    {
        $this->assertSame([], (new Flow([], []))->unresolvedCalls());
    }
}
