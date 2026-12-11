<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;

/**
 * Tracks the type that assignments give to variables and `$this->prop`:
 *
 * - `$var = new Foo()` (also `$x ?? new Foo()`): `$var` becomes Foo.
 * - `$b = $a`, `$b = $this->prop`, `$this->b = $a`, `$this->b = $this->a`: the target
 *   inherits the source type when the source is typed (typed parameter, typed property).
 * - `$var = <anything else>`: `$var` loses the type it had (the parameter type no longer
 *   describes it). The type is dropped on leave, so the right-hand side
 *   (`$m = $m->next()`) is still resolved with the old type.
 *
 * Populates VisitorContext so that MethodCallVisitor can resolve `$var->method()` and
 * `$this->prop->method()` to the correct class.
 *
 * Not tracked: reassignment through foreach/list()/catch/by-reference arguments, and
 * closure parameters that shadow an outer variable.
 *
 * @internal
 */
final class LocalAssignVisitor implements NodeVisitor
{
    /**
     * For `$var = <untyped>`: the binding `$var` had when the assignment was entered. On leave,
     * it is dropped only if still the same one (another visitor may have typed it in between,
     * e.g. HttpFacadeCallVisitor for `$client = Http::timeout(5)`).
     *
     * @var \WeakMap<Node\Expr\Assign, TypeBinding>
     */
    private \WeakMap $bindingBeforeReassign;

    public function __construct()
    {
        $this->bindingBeforeReassign = new \WeakMap();
    }

    /**
     * @internal
     */
    public function supports(Node $node): bool
    {
        return $node instanceof Node\Expr\Assign;
    }

    /**
     * @internal
     */
    public function enter(Node $node, VisitorContext $context): void
    {
        /** @var Node\Expr\Assign $node */

        if ($context->currentNodeId() === null) {
            return;
        }

        // Extract the New_ expression from the RHS.
        // Handles both:
        //   $var = new Foo()
        //   $var = $something ?? new Foo()
        $newExpr = $this->extractNewExpr($node->expr);

        if ($newExpr !== null) {
            $className = $newExpr->class->toString();
            if ($className === 'self' || $className === 'static') {
                $fqn = $context->currentClass() ?? $className;
            } else {
                $fqn = $context->resolveClass($className);
            }

            // ── Local variable: $var = new Foo() ─────────────────────────────
            if ($node->var instanceof Node\Expr\Variable && is_string($node->var->name)) {
                $context->setLocalVariableType($node->var->name, $fqn);
            }

            // ── Property assignment: $this->prop = ... ?? new Foo() ─────────
            $property = $this->thisPropertyName($node->var);
            if ($property !== null) {
                $context->setPropertyType($property, $fqn);
            }

            return;
        }

        $inherited = $this->bindingOf($node->expr, $context);
        if ($inherited === null) {
            if ($node->var instanceof Node\Expr\Variable && is_string($node->var->name) && $node->var->name !== 'this') {
                $previous = $context->getLocalVariableBinding($node->var->name);
                if ($previous !== null) {
                    $this->bindingBeforeReassign[$node] = $previous;
                }
            }
            return;
        }

        if ($node->var instanceof Node\Expr\Variable && is_string($node->var->name) && $node->var->name !== 'this') {
            $context->setLocalVariableBinding($node->var->name, $inherited);
            return;
        }

        // A property that already has a type (declared, or set earlier) keeps it.
        $property = $this->thisPropertyName($node->var);
        if ($property !== null && $context->getPropertyBinding($property) === null) {
            $context->setPropertyBinding($property, $inherited);
        }
    }

    /**
     * Type of the right-hand side when it is just a typed variable or `$this->prop`.
     */
    private function bindingOf(Node\Expr $expr, VisitorContext $context): ?TypeBinding
    {
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name) && $expr->name !== 'this') {
            return $context->getLocalVariableBinding($expr->name);
        }

        $property = $this->thisPropertyName($expr);

        return $property !== null ? $context->getPropertyBinding($property) : null;
    }

    private function thisPropertyName(Node\Expr $expr): ?string
    {
        if (
            $expr instanceof Node\Expr\PropertyFetch &&
            $expr->var instanceof Node\Expr\Variable &&
            $expr->var->name === 'this' &&
            $expr->name instanceof Node\Identifier
        ) {
            return $expr->name->toString();
        }

        return null;
    }

    /**
     * Extracts the New_ expression from an assignment RHS, supporting:
     * - new Foo()
     * - $something ?? new Foo()
     */
    private function extractNewExpr(Node\Expr $expr): ?Node\Expr\New_
    {
        if ($expr instanceof Node\Expr\New_ && $expr->class instanceof Node\Name) {
            return $expr;
        }

        if (
            $expr instanceof Node\Expr\NullCoalesce &&
            $expr->right instanceof Node\Expr\New_ &&
            $expr->right->class instanceof Node\Name
        ) {
            return $expr->right;
        }

        return null;
    }

    /**
     * @internal
     */
    public function leave(Node $node, VisitorContext $context): void
    {
        /** @var Node\Expr\Assign $node */

        // Reassigned to something that does not carry a type: drop the old one.
        // Done on leave so the right-hand side was still resolved with the old type.
        $previous = $this->bindingBeforeReassign[$node] ?? null;
        if (
            $previous !== null
            && $node->var instanceof Node\Expr\Variable
            && is_string($node->var->name)
            && $context->getLocalVariableBinding($node->var->name) === $previous
        ) {
            $context->forgetLocalVariableType($node->var->name);
        }
    }
}
