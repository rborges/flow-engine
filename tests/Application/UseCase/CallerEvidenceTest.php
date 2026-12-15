<?php

declare(strict_types=1);

namespace Tests\Application\UseCase;

use FlowEngine\Application\Policy\DefaultNodeVisibilityPolicy;
use FlowEngine\Application\ProjectMap\ProjectLookupBuilder;
use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Application\UseCase\AnalyzeImpact;
use FlowEngine\Application\UseCase\AssessNodeImpact;
use FlowEngine\Application\UseCase\ScoreChangeRisk;
use FlowEngine\Domain\Analysis\CallerEvidence;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Analysis\OrphanCodeDetector;
use FlowEngine\Domain\Analysis\RiskScorer;
use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\UnresolvedCall;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use FlowEngine\Infrastructure\Analyzer\FlowBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryFlowRepository;

/**
 * CA2 (SPEC-PRECISAO-CHAMADORES): fan-in e uma cota inferior, e tudo o que o
 * grafo nao sabe resolver aparece nos payloads em vez de sumir.
 */
final class CallerEvidenceTest extends TestCase
{
    private string $file;

    private string $tempBase;

    protected function setUp(): void
    {
        $this->tempBase = tempnam(sys_get_temp_dir(), 'fe-ca2-');
        $this->file = $this->tempBase . '.php';
        file_put_contents($this->file, '<?php
namespace App;
class Mailer { public function send(): void {} }
class Job {
    private $mailer;
    public function handle($m): void { $m->send(); }
    public function notify(): void { $this->mailer->send(); }
    public function send(): void {}
}
class Svc {
    private $mailer;
    public function run(): void { $this->mailer->send(); }
}
');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @unlink($this->tempBase);
    }

    private function parsedFlow(): Flow
    {
        $ast = (new AstParser(new DefaultNodeFactory()))->parse($this->file);

        return (new FlowBuilder(new DefaultNodeVisibilityPolicy()))
            ->build($ast['nodes'], $ast['edges'], null, $ast['unresolved']);
    }

    private function repository(Flow $flow): InMemoryFlowRepository
    {
        return new InMemoryFlowRepository($flow->nodes(), $flow->edges(), $flow->unresolvedCalls());
    }

    public function test_orphans_do_not_mark_target_of_unresolved_calls_as_safe_to_remove(): void
    {
        $flow = $this->parsedFlow();
        $detector = new OrphanCodeDetector($flow, new MetricsAnalyzer($flow));

        $byId = [];
        foreach ($detector->orphanMethods() as $orphan) {
            $byId[$orphan->nodeId] = $orphan;
        }

        $this->assertArrayHasKey('App\Mailer::send', $byId, 'fan-in 0: still a candidate');
        $this->assertFalse($byId['App\Mailer::send']->isSafeToRemove());
        $this->assertStringContainsString('unresolved call(s) named send', $byId['App\Mailer::send']->reason);
        $this->assertSame(3, $byId['App\Mailer::send']->possibleCallersTotal);
        $this->assertSame(3, $byId['App\Mailer::send']->toArray()['possibleCallersTotal']);
    }

    public function test_impact_lists_possible_callers_next_to_the_proven_ones(): void
    {
        $parsed = $this->parsedFlow();
        $flow = new Flow($parsed->nodes(), [...$parsed->edges(), new Edge('App\Svc::run', 'App\Mailer::send', 'send', 'method_call')], null, $parsed->unresolvedCalls());
        $result = (new AnalyzeImpact($this->repository($flow)))->execute('App\Mailer::send');

        $this->assertSame(['node', 'impact', 'fanInIsLowerBound', 'inferredCallers', 'possibleCallers', 'possibleCallersTotal'], array_keys($result));
        $this->assertSame(['upstream' => ['App\Svc::run'], 'downstream' => []], $result['impact']);
        $this->assertTrue($result['fanInIsLowerBound']);
        $this->assertSame(['App\Job::handle', 'App\Job::notify', 'App\Svc::run'], array_column($result['possibleCallers'], 'fromNodeId'));
        $this->assertSame(3, $result['possibleCallersTotal']);
    }

    public function test_impact_without_caller_evidence_has_empty_lists(): void
    {
        $result = (new AnalyzeImpact($this->repository($this->parsedFlow())))->execute('App\Svc::run');

        $this->assertSame([false, [], [], 0], [$result['fanInIsLowerBound'], $result['inferredCallers'], $result['possibleCallers'], $result['possibleCallersTotal']]);
    }

    public function test_orphan_without_evidence_keeps_its_confidence(): void
    {
        $flow = new Flow([
            new Node('App\Dead', 'unused', __FILE__, 1),
            new Node('App\HomeController', 'index', __FILE__, 1),
        ], []);
        $orphans = (new OrphanCodeDetector($flow, new MetricsAnalyzer($flow)))->orphanMethods();

        $this->assertTrue($orphans[0]->isSafeToRemove());
        $this->assertSame(0, $orphans[0]->possibleCallersTotal);
    }

    public function test_orphan_with_only_inferred_caller_is_not_safe_to_remove(): void
    {
        $flow = new Flow(
            [new Node('App\Impl', 'run', __FILE__, 1), new Node('App\Caller', 'go', __FILE__, 2)],
            [new Edge('App\Caller::go', 'App\Impl::run', 'run', 'method_call', Edge::INFERRED)]
        );

        $byId = [];
        foreach ((new OrphanCodeDetector($flow, new MetricsAnalyzer($flow)))->orphanMethods() as $o) {
            $byId[$o->nodeId] = $o;
        }

        $this->assertArrayHasKey('App\Impl::run', $byId);
        $this->assertFalse($byId['App\Impl::run']->isSafeToRemove());
        $this->assertStringContainsString('1 inferred caller(s)', $byId['App\Impl::run']->reason);
    }

    public function test_orphan_stats_do_not_count_orphans_with_caller_evidence_as_high_confidence(): void
    {
        $flow = $this->parsedFlow();
        $detector = new OrphanCodeDetector($flow, new MetricsAnalyzer($flow));

        $capped = array_filter(
            $detector->orphanMethods(),
            fn($o) => $o->possibleCallersTotal > 0
        );
        $this->assertNotEmpty($capped);
        foreach ($capped as $orphan) {
            $this->assertGreaterThan(0.7, $orphan->confidence, 'precondition: capped orphan would be counted as high');
        }

        $uncapped = array_filter(
            $detector->orphanMethods(),
            fn($o) => $o->possibleCallersTotal === 0 && $o->confidence > 0.7
        );
        $this->assertSame(count($uncapped), $detector->stats()['highConfidenceOrphans']);
    }

    public function test_orphan_stats_do_not_count_inferred_only_orphans_as_high_confidence(): void
    {
        $flow = new Flow(
            [new Node('App\\Impl', 'run', __FILE__, 1), new Node('App\\Caller', 'go', __FILE__, 2)],
            [new Edge('App\\Caller::go', 'App\\Impl::run', 'run', 'method_call', Edge::INFERRED)]
        );
        $detector = new OrphanCodeDetector($flow, new MetricsAnalyzer($flow));

        $inferredOnly = array_values(array_filter($detector->orphanMethods(), fn($o) => $o->nodeId === 'App\\Impl::run'));
        $this->assertGreaterThan(0.7, $inferredOnly[0]->confidence, 'precondition');
        $this->assertSame(
            count(array_filter($detector->orphanMethods(), fn($o) => $o->nodeId !== 'App\\Impl::run' && $o->confidence > 0.7)),
            $detector->stats()['highConfidenceOrphans']
        );
    }

    public function test_impact_lists_possible_callers_and_flags_fan_in_as_lower_bound(): void
    {
        $repo = $this->repository($this->parsedFlow());
        $useCase = new AssessNodeImpact(new AnalyzeImpact($repo), new RiskScorer(), $repo);

        $payload = $useCase->execute('App\Mailer::send')->toArray();

        $this->assertTrue($payload['fanInIsLowerBound']);
        $this->assertSame(0, $payload['fanIn']);
        $this->assertSame([], $payload['inferredCallers']);
        $this->assertSame(3, $payload['possibleCallersTotal']);

        $callers = array_column($payload['possibleCallers'], 'fromNodeId');
        $this->assertContains('App\Job::handle', $callers);
        $this->assertContains('App\Job::notify', $callers);
        $this->assertContains('App\Svc::run', $callers);

        $handle = $payload['possibleCallers'][array_search('App\Job::handle', $callers, true)];
        $this->assertSame('$m', $handle['receiver']);
        $this->assertSame($this->file, $handle['file']);
        $this->assertSame(6, $handle['line']);
    }

    public function test_risk_payload_carries_caller_evidence(): void
    {
        $repo = $this->repository($this->parsedFlow());

        $payload = (new ScoreChangeRisk(new RiskScorer(), $repo))->execute('App\Mailer::send')->toArray();

        $this->assertTrue($payload['fanInIsLowerBound']);
        $this->assertSame(3, $payload['possibleCallersTotal']);
    }

    public function test_node_lookup_carries_caller_evidence(): void
    {
        $result = (new ProjectLookupBuilder())
            ->lookupProject('/tmp', $this->parsedFlow(), 'node', 'App\Mailer::send', 'summary', 1)
            ->toArray();

        $this->assertTrue($result['fanInIsLowerBound']);
        $this->assertContains('App\Job::handle', array_column($result['possibleCallers'], 'fromNodeId'));
    }

    public function test_possible_callers_are_capped_but_total_is_exact(): void
    {
        $calls = [];
        for ($i = 0; $i < 25; $i++) {
            $calls[] = new UnresolvedCall("App\\C{$i}::run", 'send', 'f.php', $i, '$x', 'php');
        }
        $flow = new Flow([new Node('App\Mailer', 'send', __FILE__, 1)], [], null, $calls);

        $payload = (new CallerEvidence($flow))->payload('App\Mailer::send');

        $this->assertCount(20, $payload['possibleCallers']);
        $this->assertSame(25, $payload['possibleCallersTotal']);
    }

    public function test_evidence_ignores_self_other_languages_dynamic_names_and_non_methods(): void
    {
        $flow = new Flow(
            [new Node('App\Mailer', 'send', __FILE__, 1), new Node('', 'send', __FILE__, 2, 'php', null, Node::TYPE_FUNCTION)],
            [],
            null,
            [
                new UnresolvedCall('App\Mailer::send', 'send', 'f.php', 1, '$x', 'php'),
                new UnresolvedCall('ts:a::b', 'send', 'f.ts', 1, 'x', 'typescript'),
                new UnresolvedCall('App\A::a', null, 'f.php', 1, '$x', 'php'),
            ]
        );
        $evidence = new CallerEvidence($flow);

        $this->assertFalse($evidence->payload('App\Mailer::send')['fanInIsLowerBound']);
        $this->assertSame([], $evidence->possibleCallers('func:send'));
        $this->assertSame([], $evidence->inferredCallers('func:send'));
    }

    public function test_fan_in_counts_only_resolved_edges(): void
    {
        $flow = new Flow(
            [new Node('App\A', 'a', __FILE__, 1), new Node('App\B', 'b', __FILE__, 2)],
            [
                new Edge('App\A::a', 'App\B::b', 'b'),
                new Edge('App\A::a', 'App\B::b', 'b', 'method_call', Edge::INFERRED),
            ]
        );
        $metrics = (new MetricsAnalyzer($flow))->metricsFor('App\B::b');

        $this->assertSame(1, $metrics->fanIn);
        $this->assertSame(['App\A::a'], (new CallerEvidence($flow))->inferredCallers('App\B::b'));
    }

    public function test_project_map_reports_call_resolution(): void
    {
        $payload = (new ProjectMapBuilder())
            ->buildForProject('/tmp/proj', $this->parsedFlow(), [], 'summary')
            ->toArray();

        $resolution = $payload['project']['callResolution'];

        $this->assertSame(0, $resolution['resolved']);
        $this->assertSame(0, $resolution['inferred']);
        $this->assertSame(3, $resolution['unresolved']);
        $this->assertSame(1.0, $resolution['unresolvedRatio']);
        $this->assertTrue($resolution['unresolvedTracked']);
        $this->assertArrayNotHasKey('byLanguage', $resolution);
    }

    public function test_catalog_map_reports_call_resolution_per_service(): void
    {
        $service = new \FlowEngine\Application\AppMap\ServiceInfo(
            name: 'svc-a',
            root: '/a',
            flow: $this->parsedFlow(),
            files: []
        );

        $payload = (new ProjectMapBuilder())
            ->buildForCatalog('/tmp/catalog.json', [], [$service], [], 'summary')
            ->toArray();

        $entry = $payload['structure']['services'][0];
        $this->assertSame('svc-a', $entry['name']);
        $this->assertSame(3, $entry['callResolution']['unresolved']);
        $this->assertTrue($entry['callResolution']['unresolvedTracked']);
    }

    public function test_call_resolution_splits_by_language_when_there_are_several(): void
    {
        $flow = new Flow(
            [
                new Node('App\A', 'a', __FILE__, 1),
                new Node('mod.B', 'b', __FILE__, 2, 'typescript'),
            ],
            [
                new Edge('App\A::a', 'App\A::x', 'x'),
                new Edge('typescript:mod.B::b', 'typescript:mod.B::y', 'y', 'ts_call'),
                new Edge('App\A::a', 'App\A', '', 'inherits'),
            ],
            null,
            [new UnresolvedCall('App\A::a', 'z', 'f.php', 1, '$x', 'php')]
        );

        $resolution = (new \FlowEngine\Domain\Analysis\CallResolution())->summarize($flow);

        $this->assertSame(2, $resolution['resolved']);
        $this->assertSame(1, $resolution['unresolved']);
        $this->assertSame(0.33, $resolution['unresolvedRatio']);
        $this->assertSame(1, $resolution['byLanguage']['php']['resolved']);
        $this->assertSame(0.5, $resolution['byLanguage']['php']['unresolvedRatio']);
        $this->assertSame(1, $resolution['byLanguage']['typescript']['resolved']);
        $this->assertTrue($resolution['byLanguage']['php']['unresolvedTracked']);
        // TypeScript/JavaScript parsers emit UnresolvedCall: 0 unresolved is a real "all resolved".
        $this->assertTrue($resolution['byLanguage']['typescript']['unresolvedTracked']);
        $this->assertSame(0.0, $resolution['byLanguage']['typescript']['unresolvedRatio']);
        $this->assertTrue($resolution['unresolvedTracked']);
    }

    public function test_call_resolution_counts_import_calls_and_flags_untracked_projects(): void
    {
        $flow = new Flow(
            [new Node('mod.A', 'a', __FILE__, 1, 'go'), new Node('mod.d', 'p', __FILE__, 2, 'dart')],
            [
                new Edge('go:mod.A::a', 'go:mod.B::b', 'b', 'go_call'),
                new Edge('dart:mod.d::p', 'dart:mod.q::q', 'q', 'import_call'),
                new Edge('go:mod.A::a', 'http:GET:/x', 'fetch', 'http_call'),
            ]
        );

        $resolution = (new \FlowEngine\Domain\Analysis\CallResolution())->summarize($flow);

        $this->assertSame(2, $resolution['resolved']);
        $this->assertSame(1, $resolution['byLanguage']['go']['resolved']);
        $this->assertSame(1, $resolution['byLanguage']['dart']['resolved']);
        // GoParser records UnresolvedCall: 0 unresolved is a real "all resolved".
        $this->assertTrue($resolution['byLanguage']['go']['unresolvedTracked']);
        $this->assertSame(0.0, $resolution['byLanguage']['go']['unresolvedRatio']);
        $this->assertFalse($resolution['byLanguage']['dart']['unresolvedTracked']);
        $this->assertNull($resolution['byLanguage']['dart']['unresolvedRatio']);
    }

    public function test_call_resolution_flags_a_project_with_only_untracked_languages(): void
    {
        $flow = new Flow(
            [new Node('mod.d', 'p', __FILE__, 1, 'dart')],
            [new Edge('dart:mod.d::p', 'dart:mod.q::q', 'q', 'import_call')]
        );

        $resolution = (new \FlowEngine\Domain\Analysis\CallResolution())->summarize($flow);

        $this->assertFalse($resolution['unresolvedTracked']);
        $this->assertNull($resolution['unresolvedRatio']);
    }

    public function test_call_resolution_counts_python_unresolved_calls_as_tracked(): void
    {
        $flow = new Flow(
            [new Node('mod.py', 'p', __FILE__, 1, 'python'), new Node('mod.q', 'q', __FILE__, 2, 'python')],
            [new Edge('python:mod.py::p', 'python:mod.q::q', 'q', 'py_call')],
            null,
            [new UnresolvedCall('python:mod.py::p', 'save', 'mod.py', 3, 'client', 'python')]
        );

        $resolution = (new \FlowEngine\Domain\Analysis\CallResolution())->summarize($flow);

        $this->assertTrue($resolution['unresolvedTracked']);
        $this->assertSame(1, $resolution['resolved']);
        $this->assertSame(1, $resolution['unresolved']);
        $this->assertSame(0.5, $resolution['unresolvedRatio']);
    }
}
