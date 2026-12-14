<?php

namespace FlowEngine\Application\UseCase;

use Closure;
use FlowEngine\Application\DTO\OrphanReportDTO;
use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Domain\Analysis\CallResolution;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Analysis\OrphanCodeDetector;
use FlowEngine\Domain\Contracts\Flow;
use FlowEngine\Domain\Contracts\FlowRepository;

final class AnalyzeOrphans
{
    /** Fracao (em %) de candidatos a orfao acima da qual a resolucao de chamadas e suspeita. */
    private const ATYPICAL_ORPHAN_PERCENTAGE = 30.0;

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
        $orphanMethods = $detector->orphanMethods();
        $orphans = array_map(fn($o) => $o->toArray(), $orphanMethods);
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

        $percentageOrphans = $suppressed === [] || $flow->nodeCount() === 0
            ? (float) $stats['percentageOrphans']
            : round((count($kept) / $flow->nodeCount()) * 100, 2);
        $entrypoints = count((new ProjectMapBuilder())->actionableEntrypoints($flow));

        $warnings = [];
        $suggestion = null;
        $status = 'ok';

        if ($flow->nodes() === []) {
            // Nada foi analisado: falta de entrypoint seria diagnostico errado; o problema e o escopo da varredura.
            $status = 'empty';
            $warnings[] = 'No nodes were analyzed, so there is nothing to evaluate.';
            $suggestion = 'Check the scan scope (context.type/scan.include in flow-engine.json) and run orphans again.';
        } elseif (!$detector->hasDetectedEntrypoints() && $entrypoints === 0 && $callersByNode === []) {
            // Rotas e scripts acionaveis do flow_map e chamadores externos declarados tambem sao raizes.
            $status = 'no_entrypoints';
            $warnings[] = 'No entrypoint detected in the project: fan-in zero describes the whole graph, so no candidate is safeToRemove.';
            $suggestion = 'Declare the real entrypoints in flow-engine.json under entrypoints.patterns '
                . '(class or method name fragments, e.g. "Handlers" or "main") or entrypoints.externalCallers, and run orphans again.';
        }

        if ($percentageOrphans > self::ATYPICAL_ORPHAN_PERCENTAGE) {
            $resolution = (new CallResolution())->summarize($flow);
            $ratio = $resolution['unresolvedRatio'];
            $warnings[] = sprintf(
                'Atypical orphan rate (%s%% of nodes); probable call resolution failure. Unresolved call rate: %s.',
                $percentageOrphans,
                $ratio === null ? 'not tracked for this language' : ($ratio * 100) . '%'
            );
        }

        return new OrphanReportDTO(
            totalOrphans: count($kept),
            highConfidenceOrphans: count(array_filter(
                $orphanMethods,
                fn($o) => !isset($callersByNode[$o->nodeId]) && $detector->isHighConfidence($o)
            )),
            suspiciousLeafNodes: $stats['suspiciousLeafNodes'],
            percentageOrphans: $percentageOrphans,
            orphans: $kept,
            suspiciousLeaves: $suspiciousLeaves,
            suppressedOrphans: $suppressed,
            unresolvedExternalCallers: $unresolved,
            entrypointsDetected: $entrypoints,
            status: $status,
            warnings: $warnings,
            suggestion: $suggestion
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
