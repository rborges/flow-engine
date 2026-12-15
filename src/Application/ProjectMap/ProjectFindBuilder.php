<?php

declare(strict_types=1);

namespace FlowEngine\Application\ProjectMap;

use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Contracts\Flow as FlowContract;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\SymbolQueryMatcher;

/**
 * Finds nodes by substring query or query batch. The match also accepts the decoded ID
 * (`user.service` finds `user%2Eservice.UserService`) and ignores separators and case
 * (`verify-integrity` = `verifyIntegrity`); see SymbolQueryMatcher.
 *
 * Designed for the flow_find MCP tool: the caller knows an approximate
 * class/method name and wants to locate it without a full project map.
 */
final class ProjectFindBuilder
{
    private const DID_YOU_MEAN_THRESHOLD = 3;

    private const VALID_TYPES = ['class', 'method', 'namespace', 'symbol'];

    /**
     * @param string|null $type  One of 'class', 'method', 'namespace', or null for all.
     * @return array<string, mixed>
     */
    public function findInProject(
        string $projectRoot,
        FlowContract $flow,
        string $query,
        ?string $type,
        int $limit
    ): array {
        $query = strtolower(trim($query));
        $limit = max(1, min(50, $limit));
        $metricsAnalyzer = new MetricsAnalyzer($flow);

        return $this->findQueryInProject($flow, $metricsAnalyzer, $query, $type, $limit);
    }

    /**
     * @param string[] $queries
     * @param string|null $type  One of 'class', 'method', 'namespace', or null for all.
     * @return array<string, mixed>
     */
    public function findManyInProject(
        string $projectRoot,
        FlowContract $flow,
        array $queries,
        ?string $type,
        int $limit
    ): array {
        $limit = max(1, min(50, $limit));
        $queries = array_values(array_unique(array_map(
            static fn(string $query): string => strtolower(trim($query)),
            $queries
        )));

        $metricsAnalyzer = new MetricsAnalyzer($flow);
        $results = [];
        $truncated = false;

        foreach ($queries as $query) {
            $result = $this->findQueryInProject($flow, $metricsAnalyzer, $query, $type, $limit);
            $results[] = $result;

            if ($result['truncated'] === true) {
                $truncated = true;
            }
        }

        return [
            'kind'           => 'node_find_batch',
            'queries'        => $queries,
            'type'           => $type,
            'limit'          => $limit,
            'totalRequested' => count($queries),
            'returned'       => count($results),
            'truncated'      => $truncated,
            'results'        => $results,
            'warnings'       => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function findQueryInProject(
        FlowContract $flow,
        MetricsAnalyzer $metricsAnalyzer,
        string $query,
        ?string $type,
        int $limit
    ): array {
        if ($query === '') {
            return [
                'kind'       => 'node_find',
                'query'      => '',
                'type'       => $type,
                'matches'    => [],
                'truncated'  => false,
                'symbols'    => [],
                'didYouMean' => [],
            ];
        }

        $nodeMatches = $this->collectNodeMatches($flow, $metricsAnalyzer, $query, $type, $limit);
        $matches = $nodeMatches['matches'];
        $truncated = $nodeMatches['truncated'];

        // Symbols are searched alongside nodes whenever the type filter doesn't
        // exclude them. This avoids hiding imports/top-level symbols (eg. `TriangleAlertIcon`)
        // behind unrelated class/method matches that share a substring.
        $symbolMatches = [];
        if ($type === 'symbol' || $type === null) {
            $symbolLimit = ($type === 'symbol') ? $limit : min(10, $limit);
            foreach ($flow->symbols()->findByName($query, $symbolLimit) as $sym) {
                $symbolMatches[] = $sym->toArray();
            }
        }

        // RF-1.2.1: a type filter with fewer than DID_YOU_MEAN_THRESHOLD matches may be
        // hiding the real target under another type (e.g. the class behind a method query).
        $didYouMean = [];
        // With type=symbol the real result set is the symbol list, not the (always empty) node matches.
        $resultCount = $type === 'symbol' ? count($symbolMatches) : count($matches);
        if ($resultCount < self::DID_YOU_MEAN_THRESHOLD) {
            $didYouMean = $this->buildDidYouMean(
                $flow,
                $metricsAnalyzer,
                $query,
                $type,
                $limit,
                array_column($matches, 'id')
            );
        }

        return [
            'kind'          => 'node_find',
            'query'         => $query,
            'type'          => $type,
            'matches'       => $matches,
            'truncated'     => $truncated,
            'symbols'       => $symbolMatches,
            'didYouMean'    => $didYouMean,
        ];
    }

    /**
     * Matches grouped by class, best match first: exact (ID or name), prefix, raw/decoded substring and,
     * last, the collapsed match (no separators). The limit cuts the worst, not whatever came last in
     * the graph. Within a quality, graph order.
     *
     * @return array{matches: array<int, array<string, mixed>>, truncated: bool}
     */
    private function collectNodeMatches(
        FlowContract $flow,
        MetricsAnalyzer $metricsAnalyzer,
        string $query,
        ?string $type,
        int $limit
    ): array {
        /** @var array<string, array{rank: int, position: int, nodeIds: string[], group: array{type: string, id: string, file: string, line: ?int, methods: string[], fan_in: int, class_node?: string}}> $groups */
        $groups = [];

        foreach ($flow->nodes() as $node) {
            $rank = $this->nodeMatchRank($node, $query, $type);
            if ($rank === null) {
                continue;
            }

            $classKey = $node->class();

            if (!isset($groups[$classKey])) {
                $groups[$classKey] = [
                    'rank'     => $rank,
                    'position' => count($groups),
                    'nodeIds'  => [],
                    'group'    => [
                        'type'    => 'class',
                        'id'      => $node->class(),
                        'file'    => $node->file(),
                        'line'    => $node->line(),
                        'methods' => [],
                        'fan_in'  => 0,
                    ],
                ];
            }
            $groups[$classKey]['rank'] = min($groups[$classKey]['rank'], $rank);

            $method = $node->method();
            if ($node->type() === Node::TYPE_CLASS) {
                $groups[$classKey]['group']['class_node'] = $node->id();
            } elseif (!in_array($method, $groups[$classKey]['group']['methods'], true)) {
                $groups[$classKey]['group']['methods'][] = $method;
            }

            $groups[$classKey]['nodeIds'][] = $node->id();
        }

        $ordered = array_values($groups);
        usort($ordered, static fn(array $a, array $b): int => [$a['rank'], $a['position']] <=> [$b['rank'], $b['position']]);

        $truncated = count($ordered) > $limit;
        $matches = [];
        foreach (array_slice($ordered, 0, $limit) as $entry) {
            $group = $entry['group'];
            // fan_in only for the groups that survive the cut: a broad query matches thousands of nodes.
            foreach ($entry['nodeIds'] as $nodeId) {
                $group['fan_in'] = max($group['fan_in'], $metricsAnalyzer->metricsFor($nodeId)->fanIn);
            }
            $line = $group['line'];
            unset($group['line']);
            $matches[] = $group + ['signature' => $this->extractSignature($group['file'], $line)];
        }

        return ['matches' => $matches, 'truncated' => $truncated];
    }

    /**
     * @param string[] $returnedIds IDs already present in the matches; never suggested again.
     * @return array<int, array<string, mixed>>
     */
    private function buildDidYouMean(
        FlowContract $flow,
        MetricsAnalyzer $metricsAnalyzer,
        string $query,
        ?string $type,
        int $limit,
        array $returnedIds = []
    ): array {
        if ($type === null || !in_array($type, self::VALID_TYPES, true)) {
            return [];
        }

        $suggestions = [];
        $seen = array_fill_keys($returnedIds, true);
        $suggestionLimit = min(5, $limit);

        foreach (['class', 'method', 'namespace'] as $candidateType) {
            if ($candidateType === $type) {
                continue;
            }

            $nodeMatches = $this->collectNodeMatches(
                $flow,
                $metricsAnalyzer,
                $query,
                $candidateType,
                $suggestionLimit
            );

            foreach ($nodeMatches['matches'] as $match) {
                if (isset($seen[$match['id']])) {
                    continue;
                }

                $seen[$match['id']] = true;
                $match['matchedType'] = $candidateType;
                $match['reason'] = "Query matches {$candidateType}, but current type filter is {$type}.";
                $suggestions[] = $match;

                if (count($suggestions) >= $suggestionLimit) {
                    return $suggestions;
                }
            }
        }

        return $suggestions;
    }

    /**
     * Best SymbolQueryMatcher rank of the node's class, method and namespace (as the type filter allows);
     * a node whose full ID is the query is exact. Null when nothing matches.
     */
    private function nodeMatchRank(Node $node, string $query, ?string $type): ?int
    {
        if ($type !== null && !in_array($type, self::VALID_TYPES, true)) {
            return null;
        }

        // Symbol-only search: nodes are not relevant
        if ($type === 'symbol') {
            return null;
        }

        $language = $node->language();
        $ranks = [];

        if ($type === null && strtolower($node->id()) === $query) {
            $ranks[] = SymbolQueryMatcher::RANK_EXACT;
        }

        if ($type === null || $type === 'class') {
            $ranks[] = SymbolQueryMatcher::rank($query, $node->class(), $language);
        }

        if (($type === null || $type === 'method') && $node->type() !== Node::TYPE_CLASS) {
            $ranks[] = SymbolQueryMatcher::rank($query, $node->method(), $language);
        }

        if ($type === null || $type === 'namespace') {
            // Namespace = everything before the last backslash in the class name
            $namespace = $this->extractNamespace($node->class());
            if ($namespace !== '') {
                $ranks[] = SymbolQueryMatcher::rank($query, $namespace, $language);
            }
        }

        $ranks = array_filter($ranks, static fn(?int $rank): bool => $rank !== null);

        return $ranks === [] ? null : min($ranks);
    }

    private function extractSignature(string $file, ?int $line): ?string
    {
        if ($line === null || $line < 1) {
            return null;
        }

        if (!is_file($file) || !is_readable($file)) {
            return null;
        }

        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return null;
        }

        $current = 0;
        $result = null;
        while (($text = fgets($handle)) !== false) {
            $current++;
            if ($current === $line) {
                $result = trim($text);
                break;
            }
        }
        fclose($handle);

        return $result !== '' ? $result : null;
    }

    private function extractNamespace(string $fqcn): string
    {
        $lastBackslash = strrpos($fqcn, '\\');
        if ($lastBackslash === false) {
            return '';
        }

        return substr($fqcn, 0, $lastBackslash);
    }
}
