<?php

namespace FlowEngine\Domain\Contracts;

use FlowEngine\Domain\Flow\FlowQuery;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\SymbolIndex;
use FlowEngine\Domain\Flow\UnresolvedCall;

interface Flow
{
    /** @return Node[] */
    public function nodes(): array;

    /** @return Edge[] */
    public function edges(): array;

    public function node(string $id): ?Node;
    public function query(): FlowQuery;
    public function nodeCount(): int;
    public function edgeCount(): int;
    public function symbols(): SymbolIndex;

    /** @return UnresolvedCall[] */
    public function unresolvedCalls(): array;

    /**
     * Chamadas não resolvidas a um método de determinado nome (sem distinguir
     * maiúsculas). Chamadas de nome dinâmico nunca casam.
     *
     * @return UnresolvedCall[]
     */
    public function unresolvedCallsByMethod(string $method): array;
}
