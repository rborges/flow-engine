<?php

namespace FlowEngine\Application\DTO;

/**
 * Risk score + factors for changing a node.
 *
 * @api
 */
final readonly class ChangeRiskDTO
{
    /**
     * @param string $nodeId Target node identifier
     * @param int $score 0-100 normalized risk score
     * @param string $level LOW/MEDIUM/HIGH/CRITICAL
     * @param array<int, array{name: string, weight: float, value: float, contribution: float}> $factors
     * @param array<string, mixed> $metrics NodeMetrics->toArray()
     * @param array<string, mixed> $metadata Optional transport metadata
     * @param array<string, mixed> $callerEvidence CallerEvidence::payload(): fanInIsLowerBound, inferredCallers, possibleCallers, possibleCallersTotal
     */
    public function __construct(
        public string $nodeId,
        public int $score,
        public string $level,
        public array $factors,
        public array $metrics,
        public array $metadata = [],
        public array $callerEvidence = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'nodeId' => $this->nodeId,
            'score' => $this->score,
            'level' => $this->level,
            'factors' => $this->factors,
            'metrics' => $this->metrics,
        ];

        $payload = array_merge($payload, $this->callerEvidence);

        // Two scales share the word "risk": `level` is the weighted change-risk score, while
        // metrics.riskLevel only looks at fan-in/fan-out thresholds. Name the second one and say
        // so when they disagree, instead of leaving LOW next to HIGH unexplained.
        $couplingLevel = $this->metrics['riskLevel'] ?? null;
        if (is_string($couplingLevel)) {
            $payload['couplingLevel'] = $couplingLevel;
            if ($couplingLevel !== $this->level) {
                $payload['levelNote'] = sprintf(
                    'level (%s) is the weighted change-risk score; couplingLevel (%s, same as metrics.riskLevel) '
                    . 'comes from fan-in/fan-out thresholds alone.',
                    $this->level,
                    $couplingLevel
                );
            }
        }

        if ($this->metadata !== []) {
            $payload['metadata'] = $this->metadata;
        }

        return $payload;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }
}
