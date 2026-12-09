<?php

namespace FlowEngine\Application\UseCase;

use Closure;
use FlowEngine\Application\DTO\OrphanReportDTO;
use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Analysis\OrphanCodeDetector;
use FlowEngine\Domain\Contracts\Flow;
use FlowEngine\Domain\Contracts\FlowRepository;

final class AnalyzeOrphans
{
    public const NO_ENTRYPOINTS_WARNING = 'No entrypoints were detected in this project: nothing is reachable from a known root, '
        . 'so orphan results are unreliable and most of the code base may be listed. Declare entrypoints.patterns '
        . 'or entrypoints.externalCallers in flow-engine.json.';

    /**
     * @param string[] $entrypointPatterns Custom patterns from flow-engine.json
     * @param array<int, array<string, mixed>> $externalCallers Normalized by ExternalCallers
     * @param Closure(array<int, array{0: ?string, 1: string}>): array<int, ?string>|null $routeResolver
     */
    public function __construct(
        private FlowRepository $repository,
        private array $entrypointPatterns = [],
        private array $externalCallers = [],
        private ?Closure $routeResolver = null,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $externalCallers Extra callers for this run (e.g. from an appmap)
     */
    public function execute(array $externalCallers = []): OrphanReportDTO
    {
        $flow = $this->repository->getFlow();
        $metrics = new MetricsAnalyzer($flow);
        $detector = new OrphanCodeDetector($flow, $metrics, $this->entrypointPatterns);

        $stats = $detector->stats();
        $orphans = array_map(fn($o) => $o->toArray(), $detector->orphanMethods());
        $suspiciousLeaves = array_map(fn($o) => $o->toArray(), $detector->suspiciousLeafNodes());

        [$callersByNode, $unresolved] = $this->resolveCallers($flow, [...$this->externalCallers, ...$externalCallers]);

        $kept = [];
        $suppressed = [];
        foreach ($orphans as $orphan) {
            $by = $callersByNode[$orphan['nodeId'] ?? ''] ?? null;
            if ($by === null) {
                $kept[] = $orphan;
                continue;
            }
            $orphan['safeToRemove'] = false;
            $orphan['suppressedBy'] = $by;
            $suppressed[] = $orphan;
        }

        $entrypoints = count((new ProjectMapBuilder())->actionableEntrypoints($flow));
        // Padrões ou chamadores externos declarados são raízes que o usuário já informou; aí o aviso só repetiria o óbvio.
        $declaredRoots = $this->entrypointPatterns !== [] || $callersByNode !== [];
        $warnings = $entrypoints === 0 && $flow->nodeCount() > 0 && !$declaredRoots ? [self::NO_ENTRYPOINTS_WARNING] : [];

        return new OrphanReportDTO(
            totalOrphans: count($kept),
            highConfidenceOrphans: $suppressed === []
                ? $stats['highConfidenceOrphans']
                : count(array_filter($kept, fn($o) => $o['confidence'] > 0.7)),
            suspiciousLeafNodes: $stats['suspiciousLeafNodes'],
            percentageOrphans: $suppressed === [] || $flow->nodeCount() === 0
                ? (float) $stats['percentageOrphans']
                : round((count($kept) / $flow->nodeCount()) * 100, 2),
            orphans: $kept,
            suspiciousLeaves: $suspiciousLeaves,
            suppressedOrphans: $suppressed,
            unresolvedExternalCallers: $unresolved,
            entrypointsDetected: $entrypoints,
            warnings: $warnings,
        );
    }

    /**
     * Alvo `METHOD /path` ou `/path` passa pelo mesmo casamento do `toNode` do appmap; o resto é id de nó.
     *
     * @param array<int, array<string, mixed>> $callers
     * @return array{0: array<string, array<int, array<string, mixed>>>, 1: array<int, array<string, mixed>>}
     */
    private function resolveCallers(Flow $flow, array $callers): array
    {
        $routes = [];
        $nodeIds = [];
        foreach ($callers as $i => $caller) {
            $target = (string) $caller['target'];
            if (isset($caller['error'])) {
                $nodeIds[$i] = null;
            } elseif (preg_match('#^(?:([A-Za-z]+)\s+)?(/\S*)$#', $target, $m) === 1) {
                $routes[$i] = [$m[1] === '' ? null : strtoupper($m[1]), $m[2]];
            } else {
                $nodeIds[$i] = $flow->node($target) !== null ? $target : null;
            }
        }

        if ($routes !== []) {
            $nodeIds += $this->routeResolver !== null ? ($this->routeResolver)($routes) : array_fill_keys(array_keys($routes), null);
        }

        $byNode = [];
        $unresolved = [];
        foreach ($callers as $i => $caller) {
            $nodeId = $nodeIds[$i] ?? null;
            if ($nodeId === null) {
                $unresolved[] = $caller;
                continue;
            }
            if (!in_array($caller, $byNode[$nodeId] ?? [], true)) {
                $byNode[$nodeId][] = $caller;
            }
        }

        return [$byNode, $unresolved];
    }
}
