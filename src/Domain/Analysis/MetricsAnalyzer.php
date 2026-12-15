<?php

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\Flow;
use FlowEngine\Domain\Flow\Node;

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

    /** Até quantos ids um conjunto upstream fica como lista antes de virar bitset. */
    private const SMALL_REACH = 64;

    /** @var array<string, int>|null Blast radius de cada id, calculado de uma vez na primeira consulta */
    private ?array $blastRadiusCache = null;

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

        foreach ($this->measuredNodes() as $node) {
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
            $this->measuredNodes()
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
     * Uma classe muito instanciada (uma exceção, um schema) não é código acoplado a refatorar.
     *
     * @return Node[]
     */
    private function measuredNodes(): array
    {
        return array_values(array_filter($this->flow->nodes(), static fn(Node $n): bool => $n->type() !== Node::TYPE_CLASS));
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
            $from = $edge->from();
            $to = $edge->to();

            // O blast radius segue também a implementação alcançada por interface.
            $this->callersByTarget[$to][] = $from;

            // Implementação alcançada por interface: evidência de chamador (CallerEvidence), não chamada.
            if ($edge->isViaInterface()) {
                continue;
            }

            // Fan-out: quantos o FROM chama
            if (!isset($this->fanOutCache[$from])) {
                $this->fanOutCache[$from] = 0;
            }
            $this->fanOutCache[$from]++;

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
     * Blast radius = quantos nodes seriam afetados se este node mudasse: todos os que o
     * alcançam pelas arestas (upstream), sem contar o próprio.
     */
    private function calculateBlastRadius(string $nodeId): int
    {
        $this->blastRadiusCache ??= $this->computeBlastRadii();

        return $this->blastRadiusCache[$nodeId] ?? 0;
    }

    /**
     * Blast radius de todos os ids de uma vez (issue #47). Uma BFS por nó custava nós × alcance;
     * aqui os ciclos viram componentes fortemente conexos (Tarjan, sobre o grafo de chamadores) e
     * o conjunto upstream de cada componente é a união dos seus membros com os conjuntos dos
     * componentes que o chamam, já prontos porque o Tarjan os emite antes. Conjunto pequeno fica
     * como lista (um utilitário chamado por milhares não segura milhares de bitsets); grande, como
     * bitset. Cada conjunto é liberado quando o último componente que dependia dele termina.
     *
     * @return array<string, int>
     */
    private function computeBlastRadii(): array
    {
        $index = [];
        foreach ($this->fanInCache as $id => $_) {
            $index[$id] ??= count($index);
        }
        foreach ($this->callersByTarget as $to => $froms) {
            $index[$to] ??= count($index);
            foreach ($froms as $from) {
                $index[$from] ??= count($index);
            }
        }
        $ids = array_keys($index);
        $total = count($ids);

        $callers = array_fill(0, $total, []);
        foreach ($this->callersByTarget as $to => $froms) {
            foreach ($froms as $from) {
                $callers[$index[$to]][] = $index[$from];
            }
        }

        [$componentOf, $components] = self::stronglyConnectedComponents($callers);

        // Quantos componentes ainda vão ler o bitset de cada componente.
        $callerComponents = [];
        $pendingReaders = array_fill(0, count($components), 0);
        foreach ($components as $c => $members) {
            $seen = [];
            foreach ($members as $v) {
                foreach ($callers[$v] as $u) {
                    $cu = $componentOf[$u];
                    if ($cu !== $c && !isset($seen[$cu])) {
                        $seen[$cu] = true;
                        $pendingReaders[$cu]++;
                    }
                }
            }
            $callerComponents[$c] = array_keys($seen);
        }

        $bytes = intdiv($total + 7, 8);
        $popcount = [];
        for ($b = 0; $b < 256; $b++) {
            $popcount[$b] = substr_count(decbin($b), '1');
        }

        $reach = [];
        $radius = [];
        foreach ($components as $c => $members) {
            $set = array_fill_keys($members, true);
            $bits = null;
            foreach ($callerComponents[$c] as $cu) {
                if (is_string($reach[$cu])) {
                    $bits = $bits === null ? $reach[$cu] : $bits | $reach[$cu];
                } else {
                    $set += $reach[$cu];
                }
                if (--$pendingReaders[$cu] === 0) {
                    unset($reach[$cu]);
                }
            }

            if ($bits === null && count($set) <= self::SMALL_REACH) {
                $count = count($set);
                $kept = $set;
            } else {
                $bits ??= str_repeat("\0", $bytes);
                foreach ($set as $v => $_) {
                    $byte = $v >> 3;
                    $bits[$byte] = chr(ord($bits[$byte]) | (1 << ($v & 7)));
                }
                $count = 0;
                foreach (count_chars($bits, 1) as $byte => $frequency) {
                    $count += $frequency * $popcount[$byte];
                }
                $kept = $bits;
            }

            foreach ($members as $v) {
                $radius[$ids[$v]] = $count - 1;
            }
            if ($pendingReaders[$c] > 0) {
                $reach[$c] = $kept;
            }
        }

        return $radius;
    }

    /**
     * Tarjan iterativo (cadeias longas estourariam a pilha). Emite cada componente depois de todos
     * os que ele alcança.
     *
     * @param array<int, int[]> $graph
     * @return array{0: array<int, int>, 1: array<int, int[]>} componente de cada vértice, componentes na ordem de emissão
     */
    private static function stronglyConnectedComponents(array $graph): array
    {
        $order = [];
        $low = [];
        $onStack = [];
        $stack = [];
        $componentOf = [];
        $components = [];
        $counter = 0;

        foreach (array_keys($graph) as $root) {
            if (isset($order[$root])) {
                continue;
            }

            $frames = [[$root, 0]];
            $order[$root] = $low[$root] = $counter++;
            $stack[] = $root;
            $onStack[$root] = true;

            while ($frames !== []) {
                $top = count($frames) - 1;
                [$v, $next] = $frames[$top];

                if ($next < count($graph[$v])) {
                    $frames[$top][1]++;
                    $w = $graph[$v][$next];
                    if (!isset($order[$w])) {
                        $order[$w] = $low[$w] = $counter++;
                        $stack[] = $w;
                        $onStack[$w] = true;
                        $frames[] = [$w, 0];
                    } elseif (isset($onStack[$w]) && $order[$w] < $low[$v]) {
                        $low[$v] = $order[$w];
                    }
                    continue;
                }

                array_pop($frames);
                if ($frames !== []) {
                    $parent = $frames[count($frames) - 1][0];
                    if ($low[$v] < $low[$parent]) {
                        $low[$parent] = $low[$v];
                    }
                }

                if ($low[$v] === $order[$v]) {
                    $c = count($components);
                    $members = [];
                    do {
                        $w = array_pop($stack);
                        unset($onStack[$w]);
                        $componentOf[$w] = $c;
                        $members[] = $w;
                    } while ($w !== $v);
                    $components[] = $members;
                }
            }
        }

        return [$componentOf, $components];
    }
}
