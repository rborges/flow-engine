<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Application\Policy\NodeVisibilityPolicy;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\SymbolIndex;

/**
 * Constrói o Flow aplicando policies de visibilidade.
 *
 * IDs duplicados são deduplicados silenciosamente (mantém última ocorrência).
 * A preferência pela última ocorrência alinha com TypeScript overloads, onde
 * o parser emite as assinaturas antes da implementação — manter a última
 * significa conservar a linha do corpo real. Preservar ordem de inserção
 * para os demais nós.
 *
 * A lista dos IDs duplicados encontrados fica disponível via lastDuplicateIds()
 * para que camadas superiores (repository/MCP) possam emitir warning.
 */
final class FlowBuilder
{
    /** @var string[] */
    private array $lastDuplicateIds = [];

    public function __construct(
        private NodeVisibilityPolicy $visibilityPolicy
    ) {
    }

    /**
     * @api
     * @param Node[] $nodes
     * @param \FlowEngine\Domain\Flow\Edge[] $edges
     * @param \FlowEngine\Domain\Flow\UnresolvedCall[] $unresolvedCalls
     */
    public function build(array $nodes, array $edges, ?SymbolIndex $symbols = null, array $unresolvedCalls = []): Flow
    {
        $nodes = array_map(
            fn(Node $node) => $node->withVisibility(
                $this->visibilityPolicy->visibility($node)
            ),
            $nodes
        );

        foreach ($nodes as $node) {
            $node->validate();
        }

        $deduped = $this->dedupeById($nodes);

        $ids = [];
        foreach ($deduped as $node) {
            $ids[$node->id()] = true;
        }

        // Origem que não virou nó (ex.: classe anônima descartada) não tem a quem atribuir a chamada.
        $unresolvedCalls = array_values(array_filter(
            $unresolvedCalls,
            static fn($call) => isset($ids[$call->fromNodeId])
        ));

        // Placeholder de import TS que ninguém trocou pelo nó real (detector ausente): a chamada não
        // vira aresta, mas também não some sem rastro.
        $nodesById = [];
        foreach ($deduped as $node) {
            $nodesById[$node->id()] = $node;
        }
        foreach ($edges as $edge) {
            if ($edge->type() === 'import_call' && str_starts_with($edge->to(), 'ts_import:')) {
                $call = CrossLanguageEdgeDetector::unresolvedFromPlaceholder($edge, $nodesById[$edge->from()] ?? null);
                if ($call !== null) {
                    $unresolvedCalls[] = $call;
                }
            }
        }

        return new Flow($deduped, $this->resolveEdges($deduped, $edges), $symbols, $unresolvedCalls);
    }

    /**
     * Resolve — ou descarta — as arestas cujo alvo só pode ser validado com o
     * grafo inteiro em mãos: function_call e include.
     *
     * Ao visitar a chamada não há como saber se a função é nativa do PHP
     * (str_replace), vem de um arquivo fora do scan (vendor) ou é do projeto.
     * Aqui, com o grafo completo, a resposta é trivial: se não virou nó, a aresta
     * não interessa. Evita depender de uma lista de builtins sempre incompleta.
     *
     * Antes de descartar, aplica a regra de resolução do próprio PHP: uma chamada
     * não-qualificada dentro de um namespace cai para a função global quando não
     * existe a versão namespaced. Sem isso, um arquivo com namespace chamando uma
     * função global do projeto perderia a aresta.
     *
     * Só afeta function_call — arestas como __parent/__trait apontam de propósito
     * para âncoras sem nó.
     *
     * @param Node[] $nodes
     * @param \FlowEngine\Domain\Flow\Edge[] $edges
     * @return \FlowEngine\Domain\Flow\Edge[]
     */
    private function resolveEdges(array $nodes, array $edges): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            $ids[$node->id()] = true;
        }

        $resolved = [];
        $idsByLowercase = null;

        foreach ($edges as $edge) {
            // Placeholder de import TS que o CrossLanguageEdgeDetector não trocou pelo nó real
            // (detector ausente): não há nó, então não há aresta; build() já o registrou como UnresolvedCall.
            if ($edge->type() === 'import_call' && str_starts_with($edge->to(), 'ts_import:')) {
                continue;
            }

            // Re-export de barrel TS (`export { X } from`) e herança TS (`ts_type`): só servem ao detector, nunca é aresta do grafo.
            if ($edge->type() === 'ts_reexport' || $edge->type() === TypeScriptTypeHierarchy::EDGE_TYPE) {
                continue;
            }

            // Aresta `inferred` de method_call/via_callable vem de tipo incerto (union/intersection) ou de
            // convenção de framework (CodeIgniter), e o visitor não sabe se a classe candidata
            // é do projeto. Só fica quando o alvo virou nó; a convenção não diferencia
            // maiúsculas (load->library('mailer') casa com a classe Mailer).
            if (in_array($edge->type(), ['method_call', 'via_callable'], true) && $edge->isInferred() && !isset($ids[$edge->to()])) {
                $idsByLowercase ??= $this->idsByLowercase($nodes);
                $match = $idsByLowercase[strtolower($edge->to())] ?? null;
                if ($match !== null) {
                    $resolved[] = $edge->withEndpoints($edge->from(), $match);
                }
                continue;
            }

            // include para fora do escopo do scan (vendor, arquivo não analisado):
            // o alvo não virou nó, então a aresta não tem o que ligar.
            if ($edge->type() === 'include') {
                if (isset($ids[$edge->to()])) {
                    $resolved[] = $edge;
                }
                continue;
            }

            if ($edge->type() !== 'function_call') {
                $resolved[] = $edge;
                continue;
            }

            if (isset($ids[$edge->to()])) {
                $resolved[] = $edge;
                continue;
            }

            $global = $this->globalFunctionId($edge->to());

            if ($global !== null && isset($ids[$global])) {
                $resolved[] = $edge->withEndpoints($edge->from(), $global);
            }
        }

        return $resolved;
    }

    /**
     * @param Node[] $nodes
     * @return array<string, string> lowercase id => id (ids que só diferem em caixa ficam de fora)
     */
    private function idsByLowercase(array $nodes): array
    {
        $map = [];
        $ambiguous = [];
        foreach ($nodes as $node) {
            $key = strtolower($node->id());
            if (isset($map[$key]) && $map[$key] !== $node->id()) {
                $ambiguous[$key] = true;
            }
            $map[$key] = $node->id();
        }

        return array_diff_key($map, $ambiguous);
    }

    /**
     * func:Namespace\nome → func:nome. Null quando o ID já é global.
     */
    private function globalFunctionId(string $functionId): ?string
    {
        if (!str_starts_with($functionId, 'func:')) {
            return null;
        }

        $fqn = substr($functionId, 5);
        $lastSeparator = strrpos($fqn, '\\');

        if ($lastSeparator === false) {
            return null;
        }

        return 'func:' . substr($fqn, $lastSeparator + 1);
    }

    /**
     * IDs duplicados detectados na última chamada a build().
     * Cada ID aparece uma única vez, ordenado alfabeticamente.
     *
     * @api
     * @return string[]
     */
    public function lastDuplicateIds(): array
    {
        return $this->lastDuplicateIds;
    }

    public function visibilityPolicy(): NodeVisibilityPolicy
    {
        return $this->visibilityPolicy;
    }

    /**
     * @param Node[] $nodes
     * @return Node[]
     */
    private function dedupeById(array $nodes): array
    {
        $positions = [];
        $duplicates = [];
        $unique = [];

        foreach ($nodes as $node) {
            $id = $node->id();
            if (isset($positions[$id])) {
                $duplicates[$id] = true;
                $unique[$positions[$id]] = $node;
                continue;
            }
            $positions[$id] = count($unique);
            $unique[] = $node;
        }

        $ids = array_keys($duplicates);
        sort($ids);
        $this->lastDuplicateIds = $ids;

        return array_values($unique);
    }
}
