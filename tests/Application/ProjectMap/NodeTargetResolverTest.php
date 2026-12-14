<?php

declare(strict_types=1);

namespace Tests\Application\ProjectMap;

use FlowEngine\Application\Policy\DefaultNodeVisibilityPolicy;
use FlowEngine\Application\ProjectMap\NodeTargetResolution;
use FlowEngine\Application\ProjectMap\NodeTargetResolver;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\FlowBuilder;
use PHPUnit\Framework\TestCase;

final class NodeTargetResolverTest extends TestCase
{
    private function flow(): Flow
    {
        $f = __FILE__;

        return (new FlowBuilder(new DefaultNodeVisibilityPolicy()))->build([
            new Node('App\\Services\\UserService', 'build', $f, 10),
            new Node('App\\Services\\UserService', 'rebuild', $f, 20),
            new Node('App\\Services\\OrderService', 'build', $f, 30),
            new Node('App\\Services\\OrderService', 'save', $f, 40),
            new Node('user%2Eservice.UserService', 'getUser', $f, 5, 'typescript'),
        ], []);
    }

    public function test_exact_id_is_exact_and_carries_no_resolution(): void
    {
        $resolution = (new NodeTargetResolver())->resolve($this->flow(), 'App\\Services\\UserService::build');

        $this->assertSame(NodeTargetResolution::EXACT, $resolution->status);
        $this->assertSame('App\\Services\\UserService::build', $resolution->id);
        $this->assertNull($resolution->resolvedTarget());
    }

    public function test_unique_dotted_name_resolves_to_the_node(): void
    {
        $resolution = (new NodeTargetResolver())->resolve($this->flow(), 'UserService.build');

        $this->assertSame(NodeTargetResolution::RESOLVED, $resolution->status);
        $this->assertSame('App\\Services\\UserService::build', $resolution->id);
        $this->assertSame(
            ['query' => 'UserService.build', 'id' => 'App\\Services\\UserService::build', 'match' => 'collapsed'],
            $resolution->resolvedTarget()
        );
    }

    public function test_best_rank_wins_over_looser_matches(): void
    {
        // `save` is the exact short name of one node; nothing else is exact.
        $resolution = (new NodeTargetResolver())->resolve($this->flow(), 'save');

        $this->assertSame(NodeTargetResolution::RESOLVED, $resolution->status);
        $this->assertSame('App\\Services\\OrderService::save', $resolution->id);
        $this->assertSame('exact', $resolution->match);
    }

    public function test_decoded_typescript_name_resolves(): void
    {
        $resolution = (new NodeTargetResolver())->resolve($this->flow(), 'user.service.UserService::getUser');

        $this->assertSame(NodeTargetResolution::RESOLVED, $resolution->status);
        $this->assertSame('typescript:user%2Eservice.UserService::getUser', $resolution->id);
    }

    public function test_several_matches_at_the_best_rank_are_ambiguous(): void
    {
        $resolution = (new NodeTargetResolver())->resolve($this->flow(), 'build');

        $this->assertSame(NodeTargetResolution::AMBIGUOUS, $resolution->status);
        $this->assertNull($resolution->id);
        $payload = $resolution->unresolvedPayload();
        $this->assertSame('node_target_unresolved', $payload['kind']);
        $this->assertSame('build', $payload['query']);
        $this->assertSame(
            ['App\\Services\\UserService::build', 'App\\Services\\OrderService::build'],
            $payload['ambiguous']
        );
        $this->assertSame('exact', $payload['match']);
        $this->assertArrayNotHasKey('didYouMean', $payload);
    }

    public function test_nothing_matching_returns_did_you_mean(): void
    {
        $resolution = (new NodeTargetResolver())->resolve($this->flow(), 'UserServce.biuld');

        $this->assertSame(NodeTargetResolution::NOT_FOUND, $resolution->status);
        $payload = $resolution->unresolvedPayload();
        $this->assertSame('node_target_unresolved', $payload['kind']);
        $this->assertArrayNotHasKey('ambiguous', $payload);
        $this->assertSame('App\\Services\\UserService::build', $payload['didYouMean'][0]);
    }

    public function test_nothing_close_returns_empty_did_you_mean(): void
    {
        $resolution = (new NodeTargetResolver())->resolve($this->flow(), 'zzqqxx');

        $this->assertSame(NodeTargetResolution::NOT_FOUND, $resolution->status);
        $this->assertSame([], $resolution->unresolvedPayload()['didYouMean']);
    }
}
