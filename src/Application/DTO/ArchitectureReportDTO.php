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
     * @param bool $isClean Indica se a arquitetura esta limpa
     * @param int $totalViolations Total de violacoes detectadas
     * @param array<string, int> $bySeverity Contagem por severidade
     * @param array<string, int> $byType Contagem por tipo
     * @param array<string, int> $layerDistribution Distribuicao por camada
     * @param array<int, array<string, mixed>> $violations Lista de violacoes
     * @param string|null $notEvaluatedReason Motivo quando nenhum node foi classificado em camada
     */
    public function __construct(
        public bool $isClean,
        public int $totalViolations,
        public array $bySeverity,
        public array $byType,
        public array $layerDistribution,
        public array $violations,
        public ?string $notEvaluatedReason = null
    ) {
    }

    /** clean, violations ou not_evaluated. */
    public function status(): string
    {
        return match (true) {
            $this->notEvaluatedReason !== null => 'not_evaluated',
            $this->isClean => 'clean',
            default => 'violations',
        };
    }

    /**
     * Serializa para array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'isClean' => $this->isClean,
            'status' => $this->status(),
            'reason' => $this->notEvaluatedReason,
            'totalViolations' => $this->totalViolations,
            'bySeverity' => $this->bySeverity,
            'byType' => $this->byType,
            'layerDistribution' => $this->layerDistribution,
            'violations' => $this->violations,
        ];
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
