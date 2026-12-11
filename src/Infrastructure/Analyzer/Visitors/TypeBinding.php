<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

/**
 * Tipo(s) conhecido(s) de uma variável local ou propriedade de $this.
 *
 * Um tipo único e declarado é `resolved`. Union/intersection, ou uma convenção de
 * framework ($this->load->library('mailer')), é `inferred`: o código não afirma
 * qual classe está ali, então cada classe candidata vira uma aresta `inferred`.
 *
 * Imutável. Value Object.
 *
 * @internal
 */
final readonly class TypeBinding
{
    /**
     * @param list<string> $classes FQNs candidatos (sem barra inicial), nunca vazio
     */
    public function __construct(
        public array $classes,
        public bool $inferred = false
    ) {
        if ($classes === []) {
            throw new \InvalidArgumentException('A type binding needs at least one class.');
        }
    }

    public static function resolved(string $class): self
    {
        return new self([$class]);
    }

    /**
     * A classe quando o tipo é uma só; null quando há mais de uma candidata.
     */
    public function singleClass(): ?string
    {
        return count($this->classes) === 1 ? $this->classes[0] : null;
    }
}
