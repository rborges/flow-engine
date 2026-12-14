<?php

namespace FlowEngine\Application\UseCase;

use FlowEngine\Application\DTO\OrphanReportDTO;
use FlowEngine\Domain\Analysis\CallResolution;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Analysis\OrphanCodeDetector;
use FlowEngine\Domain\Contracts\FlowRepository;

final class AnalyzeOrphans
{
    /** Fracao (em %) de candidatos a orfao acima da qual a resolucao de chamadas e suspeita. */
    private const ATYPICAL_ORPHAN_PERCENTAGE = 30.0;

    /**
     * @param string[] $entrypointPatterns Custom patterns from flow-engine.json
     */
    public function __construct(
        private FlowRepository $repository,
        private array $entrypointPatterns = []
    ) {
    }

    public function execute(): OrphanReportDTO
    {
        $flow = $this->repository->getFlow();
        $metrics = new MetricsAnalyzer($flow);
        $detector = new OrphanCodeDetector($flow, $metrics, $this->entrypointPatterns);

        $stats = $detector->stats();
        $orphans = array_map(fn($o) => $o->toArray(), $detector->orphanMethods());
        $suspiciousLeaves = array_map(fn($o) => $o->toArray(), $detector->suspiciousLeafNodes());

        $warnings = [];
        $suggestion = null;
        $status = 'ok';

        if ($flow->nodes() === []) {
            // Nada foi analisado: falta de entrypoint seria diagnostico errado; o problema e o escopo da varredura.
            $status = 'empty';
            $warnings[] = 'No nodes were analyzed, so there is nothing to evaluate.';
            $suggestion = 'Check the scan scope (context.type/scan.include in flow-engine.json) and run orphans again.';
        } elseif (!$detector->hasDetectedEntrypoints()) {
            $status = 'no_entrypoints';
            $warnings[] = 'No entrypoint detected in the project: fan-in zero describes the whole graph, so no candidate is safeToRemove.';
            $suggestion = 'Declare the real entrypoints in flow-engine.json under entrypoints.patterns '
                . '(class or method name fragments, e.g. "Handlers" or "main") and run orphans again.';
        }

        if ($stats['percentageOrphans'] > self::ATYPICAL_ORPHAN_PERCENTAGE) {
            $resolution = (new CallResolution())->summarize($flow);
            $ratio = $resolution['unresolvedRatio'];
            $warnings[] = sprintf(
                'Atypical orphan rate (%s%% of nodes); probable call resolution failure. Unresolved call rate: %s.',
                $stats['percentageOrphans'],
                $ratio === null ? 'not tracked for this language' : ($ratio * 100) . '%'
            );
        }

        return new OrphanReportDTO(
            totalOrphans: $stats['totalOrphans'],
            highConfidenceOrphans: $stats['highConfidenceOrphans'],
            suspiciousLeafNodes: $stats['suspiciousLeafNodes'],
            percentageOrphans: $stats['percentageOrphans'],
            orphans: $orphans,
            suspiciousLeaves: $suspiciousLeaves,
            status: $status,
            warnings: $warnings,
            suggestion: $suggestion
        );
    }
}
