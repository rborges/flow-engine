<?php

namespace FlowEngine\Application\UseCase;

use FlowEngine\Application\DTO\ArchitectureReportDTO;
use FlowEngine\Domain\Analysis\ArchitectureValidator;
use FlowEngine\Domain\Contracts\FlowRepository;

final class AnalyzeArchitecture
{
    /**
     * @param array<string, string[]> $customLayers Layer name => namespace prefixes
     */
    public function __construct(
        private FlowRepository $repository,
        private array $customLayers = []
    ) {
    }

    public function execute(): ArchitectureReportDTO
    {
        $flow = $this->repository->getFlow();
        $validator = new ArchitectureValidator($flow, $this->customLayers);

        $stats = $validator->stats();
        $violations = $validator->detectViolations();
        $distribution = $validator->layerDistribution();
        $reason = $this->notEvaluatedReason($distribution);

        return new ArchitectureReportDTO(
            isClean: $reason === null && $validator->isClean(),
            totalViolations: $stats['totalViolations'],
            bySeverity: $stats['bySeverity'],
            byType: $stats['byType'],
            layerDistribution: $distribution,
            violations: $violations,
            notEvaluatedReason: $reason
        );
    }

    /**
     * @param array<string, int> $distribution
     */
    private function notEvaluatedReason(array $distribution): ?string
    {
        $total = array_sum($distribution);
        if ($total === 0) {
            return 'No nodes were analyzed.';
        }

        if ($total === ($distribution['Unknown'] ?? 0)) {
            return "None of the {$total} nodes maps to a layer (all are Unknown); set architecture.layers in flow-engine.json.";
        }

        return null;
    }
}
