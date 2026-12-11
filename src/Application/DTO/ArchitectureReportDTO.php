<?php

namespace FlowEngine\Application\DTO;

/**
 * DTO readonly com relatorio de violacoes arquiteturais.
 *
 * @api
 */
final readonly class ArchitectureReportDTO
{
    /**
     * @param bool|null $isClean Indica se a arquitetura esta limpa; null quando nao foi avaliada (status not_evaluated)
     * @param int $totalViolations Total de violacoes detectadas
     * @param array<string, int> $bySeverity Contagem por severidade
     * @param array<string, int> $byType Contagem por tipo
     * @param array<string, int> $layerDistribution Distribuicao por camada
     * @param array<int, array<string, mixed>> $violations Lista de violacoes
     * @param string $status 'evaluated' | 'not_evaluated'
     * @param string|null $reason Motivo quando not_evaluated
     * @param array{classified: int, unknown: int, ratio: float}|null $coverage Cobertura de camadas
     * @param string[] $warnings Avisos visiveis (cobertura baixa, nao avaliado)
     */
    public function __construct(
        public ?bool $isClean,
        public int $totalViolations,
        public array $bySeverity,
        public array $byType,
        public array $layerDistribution,
        public array $violations,
        public string $status = 'evaluated',
        public ?string $reason = null,
        public ?array $coverage = null,
        public array $warnings = []
    ) {
    }

    /**
     * Serializa para array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $report = [
            'status' => $this->status,
            'isClean' => $this->isClean,
            'totalViolations' => $this->totalViolations,
            'bySeverity' => $this->bySeverity,
            'byType' => $this->byType,
            'layerDistribution' => $this->layerDistribution,
            'violations' => $this->violations,
        ];

        if ($this->reason !== null) {
            $report['reason'] = $this->reason;
        }
        if ($this->coverage !== null) {
            $report['coverage'] = $this->coverage;
        }
        if ($this->warnings !== []) {
            $report['warnings'] = $this->warnings;
        }

        return $report;
    }

    /**
     * Serializa para JSON.
     *
     * @return string
     */
    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }
}
