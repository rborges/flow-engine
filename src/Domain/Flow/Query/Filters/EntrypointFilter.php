<?php

namespace FlowEngine\Domain\Flow\Query\Filters;

use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeCollection;

/**
 * Filtra apenas entry points (nodes sem upstream).
 * 
 * Entry point = método que não é chamado por ninguém no Flow.
 * Geralmente são: controllers, commands, event handlers, cron jobs.
 */
final class EntrypointFilter
{
    public function __construct(
        private Flow $flow
    ) {
    }

    /**
     * @internal 
     */
    public function apply(NodeCollection $nodes): NodeCollection
    {
        // Coletar targets de edges resolved (nodes com chamador provado). Arestas
        // inferred são palpite: não provam chamador (ver CallerEvidence::inferredCallers).
        $calledNodes = [];
        foreach ($this->flow->edges() as $edge) {
            if ($edge->isInferred()) {
                continue;
            }
            $calledNodes[$edge->to()] = true;
        }

        // Filtrar nodes que NÃO aparecem como targets
        $filtered = [];
        foreach ($nodes->all() as $node) {
            // Uma classe sem quem a instancie não é algo que se executa.
            if (!isset($calledNodes[$node->id()]) && $node->type() !== Node::TYPE_CLASS) {
                $filtered[] = $node;
            }
        }

        return new NodeCollection($filtered);
    }
}