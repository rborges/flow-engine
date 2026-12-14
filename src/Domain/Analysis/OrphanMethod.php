<?php

namespace FlowEngine\Domain\Analysis;

/**
 * Representa um método potencialmente órfão.
 */
final readonly class OrphanMethod
{
    /** Confiança mínima para safeToRemove. */
    public const SAFE_TO_REMOVE_THRESHOLD = 0.8;

    public function __construct(
        public string $nodeId,
        public string $reason,
        public float $confidence,
        public int $possibleCallersTotal = 0
    ) {
    }

    /**
     * Retorna nível de confiança em formato texto.
     */
    public function confidenceLevel(): string
    {
        if ($this->confidence >= self::SAFE_TO_REMOVE_THRESHOLD) {
            return 'VERY_HIGH';
        }

        if ($this->confidence >= 0.6) {
            return 'HIGH';
        }

        if ($this->confidence >= 0.4) {
            return 'MEDIUM';
        }

        return 'LOW';
    }

    /**
     * Confiança como porcentagem.
     */
    public function confidencePercentage(): int
    {
        return (int) round($this->confidence * 100);
    }

    /**
     * Verifica se é seguro remover.
     */
    public function isSafeToRemove(): bool
    {
        return $this->confidence >= self::SAFE_TO_REMOVE_THRESHOLD;
    }

    /**
     * Serializa para array.
     */
    public function toArray(): array
    {
        return [
            'nodeId' => $this->nodeId,
            'reason' => $this->reason,
            'confidence' => $this->confidence,
            'confidencePercentage' => $this->confidencePercentage(),
            'confidenceLevel' => $this->confidenceLevel(),
            'safeToRemove' => $this->isSafeToRemove(),
            'possibleCallersTotal' => $this->possibleCallersTotal,
        ];
    }
}
