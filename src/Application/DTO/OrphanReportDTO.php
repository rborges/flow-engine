<?php

namespace FlowEngine\Application\DTO;

/**
 * DTO readonly com relatorio de codigo orfao.
 *
 * @api
 */
final readonly class OrphanReportDTO
{
    /**
     * @param int $totalOrphans Total de orfaos
     * @param int $highConfidenceOrphans Total de orfaos com alta confianca
     * @param int $suspiciousLeafNodes Total de leaf nodes suspeitos
     * @param float $percentageOrphans Percentual de orfaos no projeto
     * @param array<int, array<string, mixed>> $orphans Lista de orfaos
     * @param array<int, array<string, mixed>> $suspiciousLeaves Lista de leaf nodes suspeitos
     * @param array<int, array<string, mixed>> $suppressedOrphans Orfaos chamados por outro sistema, com `suppressedBy`
     * @param array<int, array<string, mixed>> $unresolvedExternalCallers Chamadores externos sem no correspondente
     * @param int|null $entrypointsDetected Entrypoints acionaveis do projeto (null quando nao calculado)
     * @param string[] $warnings Avisos sobre a confiabilidade do relatorio
     */
    public function __construct(
        public int $totalOrphans,
        public int $highConfidenceOrphans,
        public int $suspiciousLeafNodes,
        public float $percentageOrphans,
        public array $orphans,
        public array $suspiciousLeaves,
        public array $suppressedOrphans = [],
        public array $unresolvedExternalCallers = [],
        public ?int $entrypointsDetected = null,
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
        return [
            'totalOrphans' => $this->totalOrphans,
            'highConfidenceOrphans' => $this->highConfidenceOrphans,
            'suspiciousLeafNodes' => $this->suspiciousLeafNodes,
            'percentageOrphans' => $this->percentageOrphans,
            'orphans' => $this->orphans,
            'suspiciousLeaves' => $this->suspiciousLeaves,
            'suppressedOrphans' => $this->suppressedOrphans,
            'unresolvedExternalCallers' => $this->unresolvedExternalCallers,
            'entrypointsDetected' => $this->entrypointsDetected,
            'warnings' => $this->warnings,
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
