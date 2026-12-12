<?php

namespace FlowEngine\Application\UseCase;

use FlowEngine\Application\DTO\ArchitectureReportDTO;
use FlowEngine\Domain\Analysis\ArchitectureValidator;
use FlowEngine\Domain\Contracts\FlowRepository;

final class AnalyzeArchitecture
{
    /**
     * @param array<string, string[]> $customLayers Layer name => namespace prefixes
     * @param string[] $configWarnings Avisos de configuracao a mostrar junto do relatorio
     */
    public function __construct(
        private FlowRepository $repository,
        private array $customLayers = [],
        private float $unknownThreshold = ArchitectureValidator::DEFAULT_UNKNOWN_THRESHOLD,
        private array $configWarnings = []
    ) {
    }

    public function execute(): ArchitectureReportDTO
    {
        $flow = $this->repository->getFlow();
        $validator = new ArchitectureValidator($flow, $this->customLayers, $this->unknownThreshold);

        $stats = $validator->stats();
        $violations = $validator->detectViolations();
        $evaluation = $validator->evaluation();
        $evaluated = $evaluation['status'] === 'evaluated';

        return new ArchitectureReportDTO(
            isClean: $evaluated ? $validator->isClean() : null,
            totalViolations: $stats['totalViolations'],
            bySeverity: $stats['bySeverity'],
            byType: $stats['byType'],
            layerDistribution: $validator->layerDistribution(),
            violations: $violations,
            status: $evaluation['status'],
            reason: $evaluation['reason'],
            coverage: $evaluation['coverage'],
            warnings: array_merge($this->configWarnings, $evaluation['warnings'])
        );
    }
}
