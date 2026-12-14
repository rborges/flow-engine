<?php

namespace FlowEngine\Domain\Flow;

use FlowEngine\Domain\Contracts\Flow as FlowContract;

final class Flow implements FlowContract
{
    /** @var Node[] */
    private array $nodes;

    /** @var Edge[] */
    private array $edges;

    private SymbolIndex $symbolIndex;

    /** @var array<string, Node>|null Lazy id index; first node wins on duplicate ids. */
    private ?array $nodeIndex = null;

    /** @var UnresolvedCall[] */
    private array $unresolvedCalls;

    /** @var array<string, UnresolvedCall[]>|null nome de método em minúsculas => chamadas */
    private ?array $unresolvedByMethod = null;

    /**
     * @param UnresolvedCall[] $unresolvedCalls
     */
    public function __construct(array $nodes, array $edges, ?SymbolIndex $symbols = null, array $unresolvedCalls = [])
    {
        $this->nodes           = $nodes;
        $this->edges           = $edges;
        $this->symbolIndex     = $symbols ?? new SymbolIndex();
        $this->unresolvedCalls = $unresolvedCalls;
    }

    /**
     * Retorna todos os nodes (entidades de Domain).
     * 
     * @internal Uso interno apenas
     * @return Node[]
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /**
     * Retorna todas as edges.
     * @api
     * @return Edge[]
     */
    public function edges(): array
    {
        return $this->edges;
    }

    /**
     * Busca node por ID (retorna entidade de Domain).
     * 
     * @internal Uso interno apenas
     * @param string $id
     * @return Node|null
     */
    public function node(string $id): ?Node
    {
        if ($this->nodeIndex === null) {
            $this->nodeIndex = [];
            foreach ($this->nodes as $node) {
                $this->nodeIndex[$node->id()] ??= $node;
            }
        }

        return $this->nodeIndex[$id] ?? null;
    }

    public function findNode(string $id): ?Node
    {
        return $this->node($id);
    }

    /**
     * Inicia query builder.
     * @api
     * @return FlowQuery
     */
    public function query(): FlowQuery
    {
        return new FlowQuery($this);
    }

    /**
     * Conta total de nodes.
     * @api
     */
    public function nodeCount(): int
    {
        return count($this->nodes);
    }

    /**
     * Conta total de edges.
     * @api
     */
    public function edgeCount(): int
    {
        return count($this->edges);
    }

    /**
     * Returns the symbol index for this flow (imports, exports, top-level identifiers).
     * @api
     */
    public function symbols(): SymbolIndex
    {
        return $this->symbolIndex;
    }

    /**
     * Chamadas cujo receptor não pôde ser tipado. Não são arestas.
     *
     * @api
     * @return UnresolvedCall[]
     */
    public function unresolvedCalls(): array
    {
        return $this->unresolvedCalls;
    }

    /**
     * Chamadas não resolvidas a um método de determinado nome (sem distinguir
     * maiúsculas, como o PHP). Chamadas de nome dinâmico nunca casam.
     *
     * @api
     * @return UnresolvedCall[]
     */
    public function unresolvedCallsByMethod(string $method): array
    {
        if ($this->unresolvedByMethod === null) {
            $this->unresolvedByMethod = [];

            foreach ($this->unresolvedCalls as $call) {
                if ($call->method !== null) {
                    $this->unresolvedByMethod[strtolower($call->method)][] = $call;
                }
            }
        }

        return $this->unresolvedByMethod[strtolower($method)] ?? [];
    }
}
