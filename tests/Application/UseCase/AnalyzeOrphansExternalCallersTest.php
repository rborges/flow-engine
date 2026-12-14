<?php

namespace Tests\Application\UseCase;

use FlowEngine\Application\AppMap\ApplicationMapBuilder;
use FlowEngine\Application\AppMap\ServiceInfo;
use FlowEngine\Application\Service\ExternalCallers;
use FlowEngine\Application\UseCase\AnalyzeOrphans;
use FlowEngine\Domain\Contracts\FlowRepository;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class AnalyzeOrphansExternalCallersTest extends TestCase
{
    private function useCase(Flow $flow, array $configCallers = []): AnalyzeOrphans
    {
        $repository = $this->createStub(FlowRepository::class);
        $repository->method('getFlow')->willReturn($flow);

        return new AnalyzeOrphans(
            $repository,
            [],
            ExternalCallers::fromConfig($configCallers),
            fn (array $routes): array => (new ApplicationMapBuilder())->resolveRoutes(
                new ServiceInfo('billing', sys_get_temp_dir(), $flow, []),
                $routes
            ),
        );
    }

    private function flow(): Flow
    {
        return new Flow([
            new Node('App\\Api\\Invoices', 'store', __FILE__, 1, 'php', ['http_method' => 'POST', 'http_path' => '/invoices']),
            new Node('App\\Api\\Invoices', 'show', __FILE__, 2, 'php', ['http_method' => 'GET', 'http_path' => '/invoices/{id}']),
            new Node('App\\Sync\\Ledger', 'pull', __FILE__, 3),
            new Node('App\\Sync\\Ledger', 'dead', __FILE__, 4),
        ], []);
    }

    /** @return array<string, array<string, mixed>> */
    private function byId(array $items): array
    {
        return array_column($items, null, 'nodeId');
    }

    public function test_config_route_and_node_id_move_orphans_to_suppressed_with_evidence(): void
    {
        $report = $this->useCase($this->flow(), [
            ['target' => 'post /invoices', 'caller' => 'erp'],
            'App\\Sync\\Ledger::pull',
            'GET /invoices/42',
        ])->execute();

        $kept = $this->byId($report->orphans);
        $suppressed = $this->byId($report->suppressedOrphans);

        $this->assertSame(['App\\Sync\\Ledger::dead'], array_keys($kept));
        $this->assertSame(
            [['target' => 'post /invoices', 'source' => 'config', 'caller' => 'erp']],
            $suppressed['App\\Api\\Invoices::store']['suppressedBy']
        );
        $this->assertSame('config', $suppressed['App\\Sync\\Ledger::pull']['suppressedBy'][0]['source']);
        $this->assertNull($suppressed['App\\Sync\\Ledger::pull']['suppressedBy'][0]['caller']);
        $this->assertArrayHasKey('App\\Api\\Invoices::show', $suppressed);
        $this->assertSame(1, $report->totalOrphans);
        $this->assertSame(25.0, $report->percentageOrphans);
        $this->assertSame([], $report->unresolvedExternalCallers);
    }

    public function test_unknown_targets_are_reported_as_unresolved(): void
    {
        $report = $this->useCase($this->flow(), ['DELETE /invoices', 'App\\Missing::node'])->execute();

        $this->assertSame([], $report->suppressedOrphans);
        $this->assertSame(
            ['DELETE /invoices', 'App\\Missing::node'],
            array_column($report->unresolvedExternalCallers, 'target')
        );
    }

    public function test_appmap_edges_into_this_service_suppress_their_target(): void
    {
        $appmap = ['appmap' => [
            'services' => [['name' => 'billing', 'root' => '/elsewhere/billing']],
            'integrationEdges' => [
                ['type' => 'http', 'fromService' => 'portal', 'fromNode' => 'Portal::checkout', 'toService' => 'billing',
                    'toNode' => 'App\\Api\\Invoices::store', 'metadata' => ['kind' => 'http']],
                ['type' => 'http', 'fromService' => 'portal', 'fromNode' => 'Portal::checkout', 'toService' => 'billing',
                    'toNode' => 'App\\Api\\Invoices::store', 'metadata' => ['kind' => 'http']],
                ['type' => 'http', 'fromService' => 'portal', 'fromNode' => 'Portal::logo', 'toService' => 'billing',
                    'toNode' => 'App\\Sync\\Ledger::pull', 'metadata' => ['kind' => 'asset']],
                ['type' => 'http', 'fromService' => 'portal', 'fromNode' => 'Portal::x', 'toService' => 'crm',
                    'toNode' => 'App\\Sync\\Ledger::dead', 'metadata' => ['kind' => 'http']],
            ],
        ]];

        $callers = ExternalCallers::fromAppMap($appmap, '/var/www/billing');
        $report = $this->useCase($this->flow())->execute($callers);
        $suppressed = $this->byId($report->suppressedOrphans);

        $this->assertSame(['App\\Api\\Invoices::store'], array_keys($suppressed));
        $this->assertSame(
            [['target' => 'App\\Api\\Invoices::store', 'source' => 'appmap', 'caller' => 'portal', 'callerNode' => 'Portal::checkout']],
            $suppressed['App\\Api\\Invoices::store']['suppressedBy']
        );
    }

    public function test_portable_appmap_matches_this_project_by_name_not_by_the_working_directory(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flow-engine-portable-' . uniqid('', true);
        $web = $base . DIRECTORY_SEPARATOR . 'web';
        mkdir($web, 0777, true);
        $cwd = getcwd();
        chdir($web);
        try {
            $callers = ExternalCallers::fromAppMap(['appmap' => [
                'services' => [['name' => 'api', 'root' => '.'], ['name' => 'web', 'root' => '.']],
                'integrationEdges' => [
                    ['type' => 'http', 'fromService' => 'web', 'fromNode' => 'Web::load', 'toService' => 'api',
                        'toNode' => 'Api::list', 'metadata' => ['kind' => 'http']],
                    ['type' => 'http', 'fromService' => 'api', 'fromNode' => 'Api::notify', 'toService' => 'web',
                        'toNode' => 'Web::hook', 'metadata' => ['kind' => 'http']],
                ],
            ]], $web);
        } finally {
            chdir((string) $cwd);
            rmdir($web);
            rmdir($base);
        }

        $this->assertSame(['Web::hook'], array_column($callers, 'target'));
    }

    public function test_suppression_keeps_high_confidence_at_zero_without_detected_entrypoints(): void
    {
        $flow = new Flow([
            new Node('App\\Sync\\Ledger', 'pull', __FILE__, 1),
            new Node('App\\Sync\\Ledger', 'dead', __FILE__, 2),
            new Node('App\\Sync\\Ledger', 'stale', __FILE__, 3),
        ], []);

        $report = $this->useCase($flow, ['App\\Sync\\Ledger::pull'])->execute();

        $this->assertCount(1, $report->suppressedOrphans);
        $this->assertSame(0, $report->highConfidenceOrphans);
    }

    public function test_appmap_without_integration_edges_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ExternalCallers::fromAppMap(['status' => 'ok'], '/var/www/billing');
    }

    public function test_appmap_without_a_service_for_this_project_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('services in the appmap: api');

        ExternalCallers::fromAppMap(
            ['appmap' => ['services' => [['name' => 'api', 'root' => '/build/repo']], 'integrationEdges' => []]],
            '/var/www/billing'
        );
    }

    public function test_invalid_config_entry_is_reported_as_unresolved_without_failing(): void
    {
        $flow = new Flow([new Node('App\\Api\\Invoices', 'store', __FILE__, 1)], []);

        $report = $this->useCase($flow, [['caller' => 'erp'], 'App\\Api\\Invoices::store'])->execute();

        $this->assertCount(1, $report->suppressedOrphans);
        $this->assertCount(1, $report->unresolvedExternalCallers);
        $this->assertStringContainsString('externalCallers[0]', $report->unresolvedExternalCallers[0]['error']);
    }

    public function test_project_without_entrypoints_warns_that_orphans_are_unreliable(): void
    {
        $report = $this->useCase(new Flow([new Node('App\\Sync\\Ledger', 'dead', __FILE__, 1)], []))->execute();

        $this->assertSame(0, $report->entrypointsDetected);
        $this->assertSame('no_entrypoints', $report->status);
        $this->assertStringContainsString('externalCallers', (string) $report->suggestion);
        $this->assertSame(0, $report->toArray()['entrypointsDetected']);
    }

    public function test_declared_external_caller_counts_as_a_root_for_the_warning(): void
    {
        $flow = new Flow([new Node('App\Sync\Ledger', 'dead', __FILE__, 1), new Node('App\Sync\Ledger', 'pull', __FILE__, 2)], []);

        $report = $this->useCase($flow, ['App\Sync\Ledger::pull'])->execute();

        $this->assertSame(0, $report->entrypointsDetected);
        $this->assertSame('ok', $report->status);
        $this->assertNull($report->suggestion);
    }

    public function test_project_with_entrypoints_has_no_warning(): void
    {
        $report = $this->useCase($this->flow())->execute();

        $this->assertSame(2, $report->entrypointsDetected);
        $this->assertSame('ok', $report->status);
    }
}
