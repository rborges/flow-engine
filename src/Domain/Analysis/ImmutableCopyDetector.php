<?php

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\Flow;
use FlowEngine\Domain\Flow\Edge;

/**
 * Reconhece o wither de entidade imutável (`withPrice()`, `withoutDeletedAt()`).
 *
 * Forma: método com prefixo `with`/`without` seguido de maiúscula ou `_`, que instancia
 * a própria classe (`new self`/`new static`/`new Classe`) e não toca outra classe:
 * as demais arestas só leem o estado da própria classe. O fan-out desse método é a
 * aridade do construtor, não lógica, e por isso ele não deve liderar os hotspots.
 */
final class ImmutableCopyDetector
{
    private const NAME_PATTERN = '/^with(?:out)?[A-Z_]/';

    private const INSTANTIATION_TYPES = ['direct_instantiation', 'instantiation'];

    /** @var array<string, list<Edge>> Arestas de saída por node ID */
    private array $outgoing = [];

    public function __construct(private readonly Flow $flow)
    {
        foreach ($flow->edges() as $edge) {
            $this->outgoing[$edge->from()][] = $edge;
        }
    }

    public function isImmutableCopy(string $nodeId): bool
    {
        $node = $this->flow->node($nodeId);
        $edges = $this->outgoing[$nodeId] ?? [];

        if ($node === null || $edges === [] || preg_match(self::NAME_PATTERN, $node->method()) !== 1) {
            return false;
        }

        $separator = strrpos($nodeId, '::');
        if ($separator === false) {
            return false;
        }
        $ownPrefix = substr($nodeId, 0, $separator) . '::';

        $instantiatesItself = false;
        foreach ($edges as $edge) {
            $target = $edge->to();

            if (in_array($edge->type(), self::INSTANTIATION_TYPES, true)) {
                if (!$this->isOwnConstructor($target, $ownPrefix)) {
                    return false;
                }
                $instantiatesItself = true;
                continue;
            }

            if (!str_starts_with($target, $ownPrefix)) {
                return false;
            }
        }

        return $instantiatesItself;
    }

    private function isOwnConstructor(string $target, string $ownPrefix): bool
    {
        // O parser PHP grava `new self`/`new static` como `<Namespace>\self::__construct`.
        return $target === $ownPrefix . '__construct'
            || preg_match('/(?:^|\\\\)(?:self|static)::__construct$/', $target) === 1;
    }
}
