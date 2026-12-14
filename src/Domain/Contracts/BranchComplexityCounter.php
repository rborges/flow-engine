<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Contracts;

use FlowEngine\Domain\Flow\Node;

/**
 * Conta ramos de decisao de um no escrito em uma linguagem sem AST PHP.
 *
 * O ComplexityAnalyzer so calcula a AST do nikic (PHP). Para outra linguagem,
 * a complexidade existe apenas se houver um contador registrado para ela;
 * sem contador o resultado e "nao calculado", nunca o valor base 1.
 */
interface BranchComplexityCounter
{
    /** Linguagem dos nos que este contador atende (mesmo valor de Node::language()). */
    public function language(): string;

    /**
     * Complexidade ciclomatica (1 + ramos) do corpo do no, ou null quando o
     * corpo nao pode ser localizado ou lido.
     */
    public function complexityOf(Node $node): ?int;
}
