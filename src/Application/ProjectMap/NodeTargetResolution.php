<?php

declare(strict_types=1);

namespace FlowEngine\Application\ProjectMap;

/**
 * Outcome of resolving a node target (NodeTargetResolver): the exact id, one approximate match,
 * several matches at the best rank, or none.
 */
final class NodeTargetResolution
{
    public const EXACT = 'exact';
    public const RESOLVED = 'resolved';
    public const AMBIGUOUS = 'ambiguous';
    public const NOT_FOUND = 'not_found';

    /**
     * @param string[] $candidates  ambiguous ids (capped)
     * @param string[] $didYouMean  near ids when nothing matched
     */
    private function __construct(
        public readonly string $status,
        public readonly string $query,
        public readonly ?string $id,
        public readonly ?string $match,
        public readonly array $candidates = [],
        public readonly int $candidateTotal = 0,
        public readonly array $didYouMean = [],
    ) {
    }

    public static function exact(string $id): self
    {
        return new self(self::EXACT, $id, $id, null);
    }

    public static function resolved(string $query, string $id, string $match): self
    {
        return new self(self::RESOLVED, $query, $id, $match);
    }

    /** @param string[] $candidates */
    public static function ambiguous(string $query, string $match, array $candidates, int $total): self
    {
        return new self(self::AMBIGUOUS, $query, null, $match, $candidates, $total);
    }

    /** @param string[] $didYouMean */
    public static function notFound(string $query, array $didYouMean): self
    {
        return new self(self::NOT_FOUND, $query, null, null, didYouMean: $didYouMean);
    }

    public function isResolved(): bool
    {
        return $this->id !== null;
    }

    /**
     * What goes into the tool payload when the target was approximate; null for an exact id,
     * so existing clients see the payload unchanged.
     *
     * @return array{query: string, id: string, match: string}|null
     */
    public function resolvedTarget(): ?array
    {
        if ($this->status !== self::RESOLVED || $this->id === null || $this->match === null) {
            return null;
        }

        return ['query' => $this->query, 'id' => $this->id, 'match' => $this->match];
    }

    /** @return array<string, mixed> */
    public function unresolvedPayload(): array
    {
        if ($this->status === self::AMBIGUOUS) {
            return [
                'kind'           => 'node_target_unresolved',
                'query'          => $this->query,
                'match'          => $this->match,
                'ambiguous'      => $this->candidates,
                'ambiguousTotal' => $this->candidateTotal,
                'hint'           => 'Several nodes match equally well; call again with one of the ambiguous ids.',
            ];
        }

        return [
            'kind'       => 'node_target_unresolved',
            'query'      => $this->query,
            'didYouMean' => $this->didYouMean,
            'hint'       => 'No node matches this target; call again with one of the didYouMean ids or use flow_find.',
        ];
    }
}
