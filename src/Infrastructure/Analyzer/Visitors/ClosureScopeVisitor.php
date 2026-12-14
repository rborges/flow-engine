<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;

/**
 * Opens a variable scope for closures and arrow functions, so the type of an outer variable
 * does not follow a parameter of the same name into the body:
 *
 * - `function (Logger $m) { ... }`: starts empty. Only the `use ($x)`/`use (&$x)` variables keep
 *   their outer type; typed parameters are bound, untyped parameters have no type.
 * - `fn($m) => ...`: sees every outer variable, but its parameters shadow them (typed or not).
 *
 * On leave the outer variables come back; a variable imported by reference that the closure
 * rebound is dropped from the outer scope (the outer code can no longer vouch for its type).
 *
 * Must run before the visitors that resolve receivers, like the other scope openers.
 *
 * @internal
 */
final class ClosureScopeVisitor implements NodeVisitor
{
    public function supports(Node $node): bool
    {
        return $node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction;
    }

    public function enter(Node $node, VisitorContext $context): void
    {
        if ($node instanceof Node\Expr\Closure) {
            $context->enterClosureScope($this->importedNames($node));
        } else {
            $context->enterArrowFunctionScope();
        }

        ParameterTypeBinder::bind($node->params, $context);
    }

    public function leave(Node $node, VisitorContext $context): void
    {
        $byReference = [];
        if ($node instanceof Node\Expr\Closure) {
            $byReference = $this->importedNames($node, byReferenceOnly: true);
        }

        $context->leaveFunctionScope($byReference);
    }

    /**
     * @return string[]
     */
    private function importedNames(Node\Expr\Closure $closure, bool $byReferenceOnly = false): array
    {
        $names = [];
        foreach ($closure->uses as $use) {
            if ($byReferenceOnly && !$use->byRef) {
                continue;
            }
            if (is_string($use->var->name)) {
                $names[] = $use->var->name;
            }
        }

        return $names;
    }
}
