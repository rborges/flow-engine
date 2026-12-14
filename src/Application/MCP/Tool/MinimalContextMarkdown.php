<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Domain\Analysis\ImmutableCopyDetector;
use FlowEngine\Domain\Contracts\Flow as FlowContract;
use FlowEngine\Domain\Flow\FlowTracer;
use FlowEngine\Domain\Flow\Node;

/** Compact Markdown context (metrics, areas, hotspots) for `flow_context` with `minimal`. */
final class MinimalContextMarkdown
{
    public function build(FlowContract $flow, ?string $entrypoint, ?string $namespace): string
    {
        $mapBuilder = new ProjectMapBuilder();
        $nodes = $this->focusedContextNodes($flow, $entrypoint, $namespace);
        $nodeIds = array_fill_keys(array_map(static fn(Node $node): string => $node->id(), $nodes), true);
        $edges = array_values(array_filter(
            $flow->edges(),
            static fn($edge): bool => isset($nodeIds[$edge->from()]) || isset($nodeIds[$edge->to()])
        ));
        $internalEdges = array_values(array_filter(
            $edges,
            static fn($edge): bool => isset($nodeIds[$edge->from()]) && isset($nodeIds[$edge->to()])
        ));
        $entrypoints = array_values(array_filter(
            $mapBuilder->actionableEntrypoints($flow),
            static fn(Node $node): bool => isset($nodeIds[$node->id()])
        ));

        $areaCounts = [];
        foreach ($nodes as $node) {
            $area = $mapBuilder->areaNameForNode($node);
            $areaCounts[$area] = ($areaCounts[$area] ?? 0) + 1;
        }
        arsort($areaCounts);

        $boundaryCounts = [];
        foreach ($entrypoints as $node) {
            $boundary = $mapBuilder->classifyEntrypoint($node);
            $boundaryCounts[$boundary] = ($boundaryCounts[$boundary] ?? 0) + 1;
        }
        arsort($boundaryCounts);

        $fanIn = [];
        $fanOut = [];
        foreach ($flow->edges() as $edge) {
            // via_interface is caller evidence, not coupling: no fan-in, fan-out or dependency.
            if ($edge->isViaInterface()) {
                continue;
            }
            $fanOut[$edge->from()] = ($fanOut[$edge->from()] ?? 0) + 1;
            if (!$edge->isInferred()) { // fan-in = só arestas resolved
                $fanIn[$edge->to()] = ($fanIn[$edge->to()] ?? 0) + 1;
            }
        }

        $immutableCopies = new ImmutableCopyDetector($flow);
        $hotspots = [];
        foreach ($nodes as $node) {
            $score = ($fanIn[$node->id()] ?? 0) + ($fanOut[$node->id()] ?? 0);
            if ($score === 0) {
                continue;
            }
            $hotspots[] = [
                'id' => $node->id(),
                'fanIn' => $fanIn[$node->id()] ?? 0,
                'fanOut' => $fanOut[$node->id()] ?? 0,
                'score' => $score,
                'immutableCopy' => $immutableCopies->isImmutableCopy($node->id()),
            ];
        }
        // Wither imutável por último: o fan-out dele é a aridade do construtor.
        usort($hotspots, static fn(array $a, array $b): int =>
            [$a['immutableCopy'], $b['score'], $a['id']] <=> [$b['immutableCopy'], $a['score'], $b['id']]);

        $externalDependencies = [];
        foreach ($edges as $edge) {
            if (!$edge->isViaInterface() && isset($nodeIds[$edge->from()]) && !isset($nodeIds[$edge->to()])) {
                $externalDependencies[$edge->to()] = ($externalDependencies[$edge->to()] ?? 0) + 1;
            }
        }
        arsort($externalDependencies);

        $title = '# Flow Engine Minimal Context';
        $focus = $entrypoint !== null
            ? "Entrypoint: `{$entrypoint}`"
            : ($namespace !== null ? "Focus: `{$namespace}`" : 'Focus: whole project');

        $lines = [
            $title,
            '',
            $focus,
            '',
            '## Metrics',
            '',
            '| Metric | Value |',
            '|---|---|',
            '| Nodes | ' . count($nodes) . ' |',
            '| Internal edges | ' . count($internalEdges) . ' |',
            '| Related edges | ' . count($edges) . ' |',
            '| Actionable entrypoints | ' . count($entrypoints) . ' |',
            '',
            '## Top Areas',
            '',
        ];

        $lines = array_merge($lines, $this->markdownCountList($areaCounts, 8, 'No areas found.'));
        $lines[] = '';
        $lines[] = '## Boundaries';
        $lines[] = '';
        $lines = array_merge($lines, $this->markdownCountList($boundaryCounts, 8, 'No actionable boundaries detected.'));
        $lines[] = '';
        $lines[] = '## Hotspots';
        $lines[] = '';

        if ($hotspots === []) {
            $lines[] = 'No coupled nodes found in this focus.';
        } else {
            foreach (array_slice($hotspots, 0, 8) as $hotspot) {
                $lines[] = sprintf(
                    '- `%s` (fan-in: %d, fan-out: %d%s)',
                    $hotspot['id'],
                    $hotspot['fanIn'],
                    $hotspot['fanOut'],
                    $hotspot['immutableCopy'] ? ', immutable copy' : ''
                );
            }
        }

        $lines[] = '';
        $lines[] = '## External Dependencies';
        $lines[] = '';
        $lines = array_merge($lines, $this->markdownCountList($externalDependencies, 8, 'No outgoing dependencies outside this focus.'));
        $lines[] = '';
        $lines[] = '## Recommended Next Lookups';
        $lines[] = '';

        $recommendedLookups = $this->minimalContextRecommendedLookups($entrypoints, $areaCounts);
        if ($recommendedLookups === []) {
            $lines[] = 'No recommended lookup is available for this focus.';
        } else {
            foreach ($recommendedLookups as $lookup) {
                $lines[] = sprintf('- `%s` `%s` - %s', $lookup['targetType'], $lookup['target'], $lookup['reason']);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return Node[]
     */
    private function focusedContextNodes(FlowContract $flow, ?string $entrypoint, ?string $namespace): array
    {
        if ($entrypoint !== null) {
            $ids = (new FlowTracer($flow))->extractSubgraph($entrypoint, 3);
            return array_values(array_filter(
                $flow->nodes(),
                static fn(Node $node): bool => isset($ids[$node->id()])
            ));
        }

        if ($namespace !== null) {
            return array_values(array_filter(
                $flow->nodes(),
                static fn(Node $node): bool => str_starts_with($node->class(), $namespace)
            ));
        }

        return $flow->nodes();
    }

    /**
     * @param array<string, int> $counts
     * @return string[]
     */
    private function markdownCountList(array $counts, int $limit, string $emptyText): array
    {
        if ($counts === []) {
            return [$emptyText];
        }

        $lines = [];
        foreach (array_slice($counts, 0, $limit, true) as $name => $count) {
            $lines[] = sprintf('- `%s`: %d', $name, $count);
        }

        return $lines;
    }

    /**
     * @param Node[] $entrypoints
     * @param array<string, int> $areaCounts
     * @return array<int, array{targetType: string, target: string, reason: string}>
     */
    private function minimalContextRecommendedLookups(array $entrypoints, array $areaCounts): array
    {
        $lookups = [];
        foreach (array_slice($entrypoints, 0, 5) as $entrypoint) {
            $lookups[] = [
                'targetType' => 'entrypoint',
                'target' => $entrypoint->id(),
                'reason' => 'Expand this runtime path with flow_lookup.',
            ];
        }

        if ($lookups !== []) {
            return $lookups;
        }

        foreach (array_slice(array_keys($areaCounts), 0, 5) as $area) {
            $lookups[] = [
                'targetType' => 'area',
                'target' => $area,
                'reason' => 'Inspect this structural area with flow_lookup.',
            ];
        }

        return $lookups;
    }
}
