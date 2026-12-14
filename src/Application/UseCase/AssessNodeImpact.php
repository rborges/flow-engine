<?php

namespace FlowEngine\Application\UseCase;

use FlowEngine\Application\DTO\NodeImpactReportDTO;
use FlowEngine\Domain\Analysis\ArchitectureValidator;
use FlowEngine\Domain\Analysis\CallerEvidence;
use FlowEngine\Domain\Analysis\ComplexityAnalyzer;
use FlowEngine\Domain\Analysis\CycleDetector;
use FlowEngine\Domain\Analysis\EventListeners;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Analysis\RiskScorer;
use FlowEngine\Domain\Contracts\BranchComplexityCounter;
use FlowEngine\Domain\Contracts\FlowRepository;
use FlowEngine\Domain\Contracts\TestCallerSource;

final class AssessNodeImpact
{
    /**
     * @param BranchComplexityCounter[] $complexityCounters complexity of non-PHP nodes (Python, TypeScript, JavaScript)
     * @param TestCallerSource|null $testCallers set when `includeTests` is on; never feeds fan-in or risk
     */
    public function __construct(
        private AnalyzeImpact $analyzeImpact,
        private RiskScorer $riskScorer,
        private FlowRepository $repository,
        private array $complexityCounters = [],
        private ?TestCallerSource $testCallers = null
    ) {
    }

    public function execute(string $nodeId): NodeImpactReportDTO
    {
        $impact = $this->analyzeImpact->execute($nodeId);
        $upstream = $impact['impact']['upstream'];
        $downstream = $impact['impact']['downstream'];

        $flow = $this->repository->getFlow();

        // Metrics
        $metricsAnalyzer = new MetricsAnalyzer($flow);
        $metrics = $metricsAnalyzer->metricsFor($nodeId);

        // Cycles
        $cycleDetector = new CycleDetector($flow);
        $cycles = $cycleDetector->detectCycles();
        $cyclesInvolved = array_values(array_filter(
            $cycles,
            fn(array $cycle) => in_array($nodeId, $cycle['nodes'], true)
        ));

        // Architecture violations involving this node
        $archValidator = new ArchitectureValidator($flow);
        $allViolations = $archValidator->detectViolations();
        $violationsInvolved = array_values(array_filter(
            $allViolations,
            fn(array $v) => $v['from'] === $nodeId || $v['to'] === $nodeId
        ));

        // Cyclomatic complexity (default to 0 for non-parseable nodes)
        $cyclomaticComplexity = 0;
        $node = $flow->node($nodeId);
        if ($node !== null) {
            try {
                $complexityAnalyzer = new ComplexityAnalyzer($flow, $this->complexityCounters);
                $cyclomaticComplexity = $complexityAnalyzer->complexityOf($node) ?? 0;
            } catch (\Throwable) {
                $cyclomaticComplexity = 0;
            }
        }

        // Risk score
        $riskScore = $this->riskScorer->score(
            $metrics,
            count($cyclesInvolved),
            count($violationsInvolved),
            $cyclomaticComplexity
        );

        return new NodeImpactReportDTO(
            nodeId: $nodeId,
            upstream: $upstream,
            downstream: $downstream,
            blastRadius: $metrics->blastRadius,
            fanIn: $metrics->fanIn,
            fanOut: $metrics->fanOut,
            riskLevel: $riskScore->level,
            complexityScore: $metrics->complexityScore(),
            cyclesInvolved: $cyclesInvolved,
            violationsInvolved: $violationsInvolved,
            riskSummary: $riskScore->toArray(),
            callerEvidence: (new CallerEvidence($flow))->payload($nodeId),
            siblingListeners: (new EventListeners($flow))->siblings($nodeId),
            testCallers: $this->testCallers?->callersOf($nodeId)
        );
    }
}
