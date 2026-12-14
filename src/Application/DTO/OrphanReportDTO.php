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
     * @param string $status 'ok' | 'no_entrypoints' (sem entrypoint detectado nada e safeToRemove) | 'empty' (nenhum no analisado)
     * @param string[] $warnings Avisos visiveis (taxa atipica de orfaos, sem entrypoint)
     * @param string|null $suggestion Proximo passo quando o relatorio nao e confiavel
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
        public string $status = 'ok',
        public array $warnings = [],
        public ?string $suggestion = null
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
            'totalOrphans' => $this->totalOrphans,
            'highConfidenceOrphans' => $this->highConfidenceOrphans,
            'suspiciousLeafNodes' => $this->suspiciousLeafNodes,
            'percentageOrphans' => $this->percentageOrphans,
            'orphans' => $this->orphans,
            'suspiciousLeaves' => $this->suspiciousLeaves,
            'suppressedOrphans' => $this->suppressedOrphans,
            'unresolvedExternalCallers' => $this->unresolvedExternalCallers,
            'entrypointsDetected' => $this->entrypointsDetected,
        ];

        if ($this->warnings !== []) {
            $report['warnings'] = $this->warnings;
        }
        if ($this->suggestion !== null) {
            $report['suggestion'] = $this->suggestion;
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
