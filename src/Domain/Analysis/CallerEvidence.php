<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\Flow;
use FlowEngine\Domain\Flow\UnresolvedCall;

/**
 * O que o grafo sabe sobre chamadores de um nó além das arestas `resolved`.
 *
 * `fanIn` conta só arestas resolved (o mínimo provado). Este serviço devolve o
 * que falta para quem decide algo a partir dele (remover, mudar, medir risco):
 *
 * - inferredCallers: origens de arestas `inferred` que chegam ao nó;
 * - possibleCallers: chamadas de método com o mesmo nome cujo receptor não foi
 *   tipado e que, portanto, podem ser chamadas ao nó;
 * - fanInIsLowerBound: true quando qualquer uma das duas existe.
 *
 * Só métodos têm chamadores possíveis: nó sem `::` no id (file:, func:) devolve vazio.
 */
final class CallerEvidence
{
    public const POSSIBLE_CALLERS_LIMIT = 20;

    /** @var array<string, string[]>|null destino => origens inferred */
    private ?array $inferredByTarget = null;

    public function __construct(private readonly Flow $flow)
    {
    }

    /**
     * @return string[] ids das origens, sem repetição
     */
    public function inferredCallers(string $nodeId): array
    {
        if (!str_contains($nodeId, '::')) {
            return [];
        }

        if ($this->inferredByTarget === null) {
            $this->inferredByTarget = [];

            foreach ($this->flow->edges() as $edge) {
                if ($edge->isInferred()) {
                    $this->inferredByTarget[$edge->to()][$edge->from()] = true;
                }
            }

            $this->inferredByTarget = array_map('array_keys', $this->inferredByTarget);
        }

        return $this->inferredByTarget[$nodeId] ?? [];
    }

    /**
     * Chamadas não resolvidas ao nome do método do nó, da mesma linguagem e de
     * outra origem que não o próprio nó.
     *
     * @return UnresolvedCall[]
     */
    public function possibleCallers(string $nodeId): array
    {
        if (!str_contains($nodeId, '::')) {
            return [];
        }

        $node = $this->flow->node($nodeId);
        $method = $node !== null ? $node->method() : substr($nodeId, (int) strrpos($nodeId, '::') + 2);

        if ($method === '') {
            return [];
        }

        return array_values(array_filter(
            $this->flow->unresolvedCallsByMethod($method),
            static fn(UnresolvedCall $call): bool => $call->fromNodeId !== $nodeId
                && ($node === null || $call->language === $node->language())
        ));
    }

    /**
     * Campos prontos para os payloads de impact, risk, lookup e orphans.
     *
     * @return array{
     *     fanInIsLowerBound: bool,
     *     inferredCallers: string[],
     *     possibleCallers: array<int, array{fromNodeId: string, file: string, line: ?int, receiver: string}>,
     *     possibleCallersTotal: int
     * }
     */
    public function payload(string $nodeId, int $limit = self::POSSIBLE_CALLERS_LIMIT): array
    {
        $inferred = $this->inferredCallers($nodeId);
        $possible = $this->possibleCallers($nodeId);

        return [
            'fanInIsLowerBound'    => $inferred !== [] || $possible !== [],
            'inferredCallers'      => $inferred,
            'possibleCallers'      => array_map(
                static fn(UnresolvedCall $call): array => [
                    'fromNodeId' => $call->fromNodeId,
                    'file'       => $call->file,
                    'line'       => $call->line,
                    'receiver'   => $call->receiver,
                ],
                array_slice($possible, 0, $limit)
            ),
            'possibleCallersTotal' => count($possible),
        ];
    }
}
