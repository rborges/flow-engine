<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;

/**
 * Tipa as variáveis do escopo atual (método ou função) pelos tipos de classe
 * dos parâmetros: `handle(Mailer $m)` faz `$m->send()` resolver para `Mailer::send`.
 *
 * Deve ser chamado depois de setMethod()/setFunction(), que zeram o escopo anterior.
 *
 * @internal
 */
final class ParameterTypeBinder
{
    /**
     * @param Node\Param[] $params
     */
    public static function bind(array $params, VisitorContext $context): void
    {
        foreach ($params as $param) {
            if (!$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
                continue;
            }

            $binding = TypeNodeResolver::resolve($param->type, $context);
            if ($binding !== null) {
                $context->setLocalVariableBinding($param->var->name, $binding);
            }
        }
    }
}
