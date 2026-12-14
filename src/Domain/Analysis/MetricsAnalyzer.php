<?php

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\Flow;

/**
 * Analisa métricas de complexidade do grafo de dependências.
 * 
 * Calcula:
 * - Fan-in (quantos chamam cada método; só arestas resolved, ver CallerEvidence)
 * - Fan-out (quantos cada método chama)
 * - Blast radius (impacto transitivo de mudanças)
 * - Hotspots (código arriscado; wither imutável marcado e listado por último)
 */
final class MetricsAnalyzer
{
    /** @var array<string, int> Cache de fan-in por node ID */
    private array $fanInCache = [];

    /** @var array<string, int> Cache de fan-out por node ID */
    private array $fanOutCache = [];

    /** @var array<string, string[]> destino => origens, na ordem das arestas (todas as confianças) */
    private array $callersByTarget = [];

    /** @var array<string, int> Blast radius já calculado por node ID */
    private array $blastRadiusCache = [];

    private ImmutableCopyDetector $immutableCopies;

    public function __construct(
        private Flow $flow
    ) {
        $this->buildCaches();
        $this->immutableCopies = new ImmutableCopyDetector($flow);
    }

    private function complexityComputedFor(string $nodeId): bool
    {
        $node = $this->flow->node($nodeId);

        // Id sem nó no grafo: sem linguagem para julgar, mantém o comportamento anterior.
        return $node === null || ComplexityAnalyzer::isComputedFor($node->language());
    }

    /**
     * Calcula métricas para um node específico.
     */
    public function metricsFor(string $nodeId): NodeMetrics
    {
        $fanIn = $this->fanInCache[$nodeId] ?? 0;
        $fanOut = $this->fanOutCache[$nodeId] ?? 0;
        $blastRadius = $this->calculateBlastRadius($nodeId);
        $riskLevel = NodeMetrics::calculateRiskLevel($fanIn, $fanOut, $blastRadius);

        return new NodeMetrics(
            nodeId: $nodeId,
            fanIn: $fanIn,
            fanOut: $fanOut,
            blastRadius: $blastRadius,
            riskLevel: $riskLevel,
            complexityComputed: $this->complexityComputedFor($nodeId),
            immutableCopy: $this->immutableCopies->isImmutableCopy($nodeId)
        );
    }

    /**
     * Retorna todos os hotspots (HIGH ou CRITICAL).
     * 
     * @api
     * @return NodeMetrics[]
     */
    public function hotspots(): array
    {
        $hotspots = [];

        foreach ($this->flow->nodes() as $node) {
            $metrics = $this->metricsFor($node->id());

            if ($metrics->isHotspot()) {
                $hotspots[] = $metrics;
            }
        }

        // Wither imutável por último (fan-out = aridade do construtor); depois complexity
        // score, blast radius e fan-in decrescentes, e o id para ordem estável no teto 100.
        usort($hotspots, fn(NodeMetrics $a, NodeMetrics $b): int =>
            [$a->immutableCopy, $b->complexityScore(), $b->blastRadius, $b->fanIn, $a->nodeId]
            <=> [$b->immutableCopy, $a->complexityScore(), $a->blastRadius, $a->fanIn, $b->nodeId]);

        return $hotspots;
    }

    /**
     * Retorna top N métodos mais acoplados.
     * 
     * @api
     * @return NodeMetrics[]
     */
    public function topCoupled(int $limit = 10): array
    {
        $metrics = [];

        foreach ($this->flow->nodes() as $node) {
            $metrics[] = $this->metricsFor($node->id());
        }

        usort($metrics, fn($a, $b) => $b->couplingScore() <=> $a->couplingScore());

        return array_slice($metrics, 0, $limit);
    }

    /**
     * Estatísticas gerais do grafo.
     * 
     * @api
     */
    public function stats(): array
    {
        $allMetrics = array_map(
            fn($node) => $this->metricsFor($node->id()),
            $this->flow->nodes()
        );

        $fanIns = array_map(fn($m) => $m->fanIn, $allMetrics);
        $fanOuts = array_map(fn($m) => $m->fanOut, $allMetrics);

        return [
            'totalNodes' => $this->flow->nodeCount(),
            'totalEdges' => $this->flow->edgeCount(),
            'avgFanIn' => count($fanIns) > 0 ? round(array_sum($fanIns) / count($fanIns), 2) : 0,
            'avgFanOut' => count($fanOuts) > 0 ? round(array_sum($fanOuts) / count($fanOuts), 2) : 0,
            'maxFanIn' => count($fanIns) > 0 ? max($fanIns) : 0,
            'maxFanOut' => count($fanOuts) > 0 ? max($fanOuts) : 0,
            'hotspotCount' => count($this->hotspots()),
        ];
    }

    /**
     * Constrói caches de fan-in e fan-out.
     * @internal 
     */
    private function buildCaches(): void
    {
        // Inicializar todos os nodes com 0
        foreach ($this->flow->nodes() as $node) {
            $this->fanInCache[$node->id()] = 0;
            $this->fanOutCache[$node->id()] = 0;
        }

        // Contar baseado nas edges
        foreach ($this->flow->edges() as $edge) {
            // Implementação alcançada por interface: evidência de chamador (CallerEvidence), não chamada.
            if ($edge->isViaInterface()) {
                continue;
            }

            $from = $edge->from();
            $to = $edge->to();

            // Fan-out: quantos o FROM chama
            if (!isset($this->fanOutCache[$from])) {
                $this->fanOutCache[$from] = 0;
            }
            $this->fanOutCache[$from]++;

            $this->callersByTarget[$to][] = $from;

            // Fan-in: só arestas resolved (mínimo provado). As inferred e as chamadas
            // não resolvidas aparecem em CallerEvidence.
            if ($edge->isInferred()) {
                continue;
            }

            if (!isset($this->fanInCache[$to])) {
                $this->fanInCache[$to] = 0;
            }
            $this->fanInCache[$to]++;
        }
    }

    /**
     * Calcula blast radius (impacto transitivo de mudanças).
     * 
     * Blast radius = quantos nodes seriam afetados se este node mudasse.
     * Usa BFS para calcular todos os nodes alcançáveis via edges.
     */
    private function calculateBlastRadius(string $nodeId): int
    {
        if (isset($this->blastRadiusCache[$nodeId])) {
            return $this->blastRadiusCache[$nodeId];
        }

        $visited = [];
        $queue = [$nodeId];
        $affected = 0;

        // Índice em vez de array_shift (O(n) por chamada); upstream vem do índice reverso,
        // não de uma varredura de todas as arestas por nó visitado (issue #32).
        for ($head = 0; $head < count($queue); $head++) {
            $current = $queue[$head];

            if (isset($visited[$current])) {
                continue;
            }

            $visited[$current] = true;

            // Não contar o próprio node
            if ($current !== $nodeId) {
                $affected++;
            }

            // Adicionar todos que CHAMAM este node (upstream)
            foreach ($this->callersByTarget[$current] ?? [] as $from) {
                if (!isset($visited[$from])) {
                    $queue[] = $from;
                }
            }
        }

        return $this->blastRadiusCache[$nodeId] = $affected;
    }
}
