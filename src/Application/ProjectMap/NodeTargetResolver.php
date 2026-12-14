<?php

declare(strict_types=1);

namespace FlowEngine\Application\ProjectMap;

use FlowEngine\Domain\Contracts\Flow as FlowContract;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeIdCodec;
use FlowEngine\Domain\Flow\SymbolQueryMatcher;

/**
 * Resolves a node target that is not an exact id (`build`, `UserService.build`) with the ranking
 * flow_find uses (SymbolQueryMatcher on the node id: exact > prefix > substring > collapsed).
 * Only the best rank counts: one node there resolves, several are ambiguous. With no match at all,
 * didYouMean lists ids whose method or class name is a near spelling of the query.
 */
final class NodeTargetResolver
{
    private const CANDIDATE_LIMIT = 20;
    private const DID_YOU_MEAN_LIMIT = 5;
    private const NAME_SEPARATORS = '/[.\\\\\/:]+/';
    private const MATCH_NAMES = [
        SymbolQueryMatcher::RANK_EXACT     => 'exact',
        SymbolQueryMatcher::RANK_PREFIX    => 'prefix',
        SymbolQueryMatcher::RANK_SUBSTRING => 'substring',
        SymbolQueryMatcher::RANK_COLLAPSED => 'collapsed',
    ];

    public function resolve(FlowContract $flow, string $target): NodeTargetResolution
    {
        $target = trim($target);
        if ($flow->node($target) !== null) {
            return NodeTargetResolution::exact($target);
        }

        $bestRank = null;
        $best = [];
        foreach ($flow->nodes() as $node) {
            $rank = SymbolQueryMatcher::rank($target, $node->id(), $node->language());
            if ($rank === null || ($bestRank !== null && $rank > $bestRank)) {
                continue;
            }
            if ($bestRank === null || $rank < $bestRank) {
                $bestRank = $rank;
                $best = [];
            }
            $best[] = $node->id();
        }

        if ($bestRank === null) {
            return NodeTargetResolution::notFound($target, $this->didYouMean($flow, $target));
        }

        $match = self::MATCH_NAMES[$bestRank];
        if (count($best) === 1) {
            return NodeTargetResolution::resolved($target, $best[0], $match);
        }

        return NodeTargetResolution::ambiguous(
            $target,
            $match,
            array_slice($best, 0, self::CANDIDATE_LIMIT),
            count($best)
        );
    }

    /**
     * Ids whose method (last query segment) or class (the segment before it, or the only one) is
     * within a small edit distance; closest first.
     *
     * @return string[]
     */
    private function didYouMean(FlowContract $flow, string $target): array
    {
        $tokens = preg_split(self::NAME_SEPARATORS, strtolower($target), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return [];
        }

        $methodToken = $tokens[count($tokens) - 1];
        $classToken = count($tokens) > 1 ? $tokens[count($tokens) - 2] : $methodToken;

        $scored = [];
        $position = 0;
        foreach ($flow->nodes() as $node) {
            $position++;
            $methodDistance = levenshtein($methodToken, strtolower($node->method()));
            $classDistance = levenshtein($classToken, $this->classShortName($node));

            $close = count($tokens) > 1
                ? $methodDistance <= $this->tolerance($methodToken) || $classDistance <= $this->tolerance($classToken)
                : min($methodDistance, $classDistance) <= $this->tolerance($methodToken);
            if (!$close) {
                continue;
            }

            $score = count($tokens) > 1 ? $methodDistance + $classDistance : min($methodDistance, $classDistance);
            $scored[] = ['id' => $node->id(), 'score' => $score, 'position' => $position];
        }

        usort($scored, static fn(array $a, array $b): int => [$a['score'], $a['position']] <=> [$b['score'], $b['position']]);

        return array_slice(array_values(array_unique(array_column($scored, 'id'))), 0, self::DID_YOU_MEAN_LIMIT);
    }

    private function tolerance(string $token): int
    {
        return max(1, intdiv(strlen($token), 3));
    }

    private function classShortName(Node $node): string
    {
        $decoded = strtolower(NodeIdCodec::decodeForLanguage($node->language(), $node->class()));
        $segments = preg_split(self::NAME_SEPARATORS, $decoded, -1, PREG_SPLIT_NO_EMPTY) ?: [$decoded];

        return (string) end($segments);
    }
}
