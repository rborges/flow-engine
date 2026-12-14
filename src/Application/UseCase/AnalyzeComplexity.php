<?php

namespace FlowEngine\Application\UseCase;

use FlowEngine\Application\DTO\ComplexityReportDTO;
use FlowEngine\Domain\Analysis\ComplexityAnalyzer;
use FlowEngine\Domain\Contracts\BranchComplexityCounter;
use FlowEngine\Domain\Contracts\FlowRepository;

final class AnalyzeComplexity
{
    /**
     * @param BranchComplexityCounter[] $counters Contadores de ramos para linguagens nao-PHP
     */
    public function __construct(
        private FlowRepository $repository,
        private array $counters = []
    ) {
    }

    public function execute(): ComplexityReportDTO
    {
        $flow = $this->repository->getFlow();
        $analyzer = new ComplexityAnalyzer($flow, $this->counters);

        $stats = $analyzer->stats();
        $complexMethods = [];

        foreach ($analyzer->findComplexMethods() as $nodeId => $data) {
            $complexMethods[] = [
                'nodeId' => $nodeId,
                'complexity' => $data['complexity'],
                'level' => $data['level'],
                'file' => $data['file'],
                'line' => $data['line'],
            ];
        }

        return new ComplexityReportDTO(
            totalMethods: $stats['total'],
            avgComplexity: $stats['avgComplexity'],
            maxComplexity: $stats['maxComplexity'],
            minComplexity: $stats['minComplexity'],
            byLevel: $stats['byLevel'],
            complexMethods: $complexMethods,
            notComputed: $stats['notComputed']
        );
    }
}
