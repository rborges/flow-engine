<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use FlowEngine\Domain\Flow\Edge;
use PhpParser\Node;

/**
 * Detects method references passed as PHP callbacks.
 *
 * Examples:
 * - array_map([$this, 'normalize'], $items)
 * - usort($items, [Sorter::class, 'compare'])
 * - call_user_func('App\Handler::handle', $payload)
 * - Closure::fromCallable([$this, 'normalize'])
 *
 * @internal
 */
final class CallableCallbackVisitor implements NodeVisitor
{
    /** @var array<string, int[]> Function name => callback argument positions */
    private const CALLBACK_ARGUMENTS = [
        'array_filter' => [1],
        'array_map' => [0],
        'array_reduce' => [1],
        'array_walk' => [1],
        'array_walk_recursive' => [1],
        'call_user_func' => [0],
        'call_user_func_array' => [0],
        'preg_replace_callback' => [1],
        'register_shutdown_function' => [0],
        'set_error_handler' => [0],
        'set_exception_handler' => [0],
        'spl_autoload_register' => [0],
        'uasort' => [1],
        'uksort' => [1],
        'usort' => [1],
    ];

    /**
     * Functions whose callback is the LAST argument (variadic array arguments come before it).
     *
     * @var string[]
     */
    private const LAST_ARGUMENT_CALLBACKS = [
        'array_udiff',
        'array_uintersect',
        'array_udiff_assoc',
        'array_uintersect_assoc',
        'array_diff_ukey',
        'array_intersect_ukey',
        'array_diff_uassoc',
        'array_intersect_uassoc',
    ];

    public function supports(Node $node): bool
    {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower($node->name->getLast());

            return isset(self::CALLBACK_ARGUMENTS[$name]) || in_array($name, self::LAST_ARGUMENT_CALLBACKS, true);
        }

        return $node instanceof Node\Expr\StaticCall
            && $node->class instanceof Node\Name
            && ltrim($node->class->toString(), '\\') === 'Closure'
            && $node->name instanceof Node\Identifier
            && $node->name->toString() === 'fromCallable';
    }

    public function enter(Node $node, VisitorContext $context): void
    {
        $fromId = $context->currentNodeId();
        if ($fromId === null) {
            return;
        }

        foreach ($this->callbackArgumentPositions($node) as $argumentPosition) {
            $callbackArg = $node->args[$argumentPosition] ?? null;
            if (!$callbackArg instanceof Node\Arg) {
                continue;
            }

            foreach ($this->resolveCallback($callbackArg->value, $context) as $callback) {
                $context->addEdge(new Edge(
                    $fromId,
                    $callback['nodeId'],
                    $callback['method'],
                    'via_callable',
                    $callback['inferred'] ? Edge::INFERRED : Edge::RESOLVED
                ));
            }
        }
    }

    public function leave(Node $node, VisitorContext $context): void
    {
        // Nothing to clean up.
    }

    /**
     * One entry per candidate class: a proven receiver gives a single `resolved` entry; a
     * receiver typed by union or by convention gives one `inferred` entry per class.
     *
     * @return list<array{nodeId: string, method: string, inferred: bool}>
     */
    private function resolveCallback(Node\Expr $expr, VisitorContext $context): array
    {
        if ($expr instanceof Node\Expr\Array_ && count($expr->items) === 2) {
            $classExpr = $expr->items[0]?->value ?? null;
            $methodExpr = $expr->items[1]?->value ?? null;

            if (!$methodExpr instanceof Node\Scalar\String_) {
                return [];
            }

            $binding = $this->resolveCallbackBinding($classExpr, $context);
            $method = $methodExpr->value;

            // PHP allows 'parent::method' as the method name of an array callable.
            // Resolve it to the parent class; any other '::' form cannot be mapped to
            // a single node, so no edge is generated (never an ID with two '::').
            if (str_starts_with(strtolower($method), 'parent::')) {
                $parent = $context->currentParent();
                $binding = $parent !== null ? TypeBinding::resolved($parent) : null;
                $method = substr($method, strlen('parent::'));
            }

            if ($binding === null || $method === '' || str_contains($method, '::')) {
                return [];
            }

            return array_map(
                static fn(string $class): array => [
                    'nodeId' => $class . '::' . $method,
                    'method' => $method,
                    'inferred' => $binding->inferred,
                ],
                $binding->classes
            );
        }

        if ($expr instanceof Node\Scalar\String_ && str_contains($expr->value, '::')) {
            [$className, $methodName] = explode('::', $expr->value, 2);
            if ($className === '' || $methodName === '') {
                return [];
            }

            // 'self'/'static'/'parent' are not namespace-relative class names; resolve
            // them to the current class context like the class-constant path below,
            // otherwise resolveClass() would point the edge at a non-existent node.
            $class = match ($className) {
                'self', 'static' => $context->currentClass(),
                'parent' => $context->currentParent(),
                // A class name inside a string literal is always fully qualified in PHP:
                // neither the namespace nor the use-map apply.
                default => ltrim($className, '\\'),
            };
            if ($class === null || $class === '' || str_contains($methodName, '::')) {
                return [];
            }

            return [[
                'nodeId' => $class . '::' . $methodName,
                'method' => $methodName,
                'inferred' => false,
            ]];
        }

        return [];
    }

    /**
     * Type of the object (or the class) a callable array points at.
     */
    private function resolveCallbackBinding(?Node\Expr $expr, VisitorContext $context): ?TypeBinding
    {
        if ($expr instanceof Node\Expr\Variable && $expr->name === 'this') {
            $class = $context->currentClass();

            return $class !== null ? TypeBinding::resolved($class) : null;
        }

        if ($expr instanceof Node\Expr\Variable && is_string($expr->name)) {
            return $context->getLocalVariableBinding($expr->name);
        }

        if ($expr instanceof Node\Expr\New_ && $expr->class instanceof Node\Name) {
            return TypeBinding::resolved($context->resolveClass($expr->class->toString()));
        }

        if ($expr instanceof Node\Expr\PropertyFetch) {
            // Only `$this->prop` has a type this visitor knows. Unknown property type: leave the
            // callback unresolved instead of assuming the containing class, which would
            // fabricate a via_callable edge to CurrentClass::method. `$x->prop` and
            // `$this->a->b` are not typed by the type of their owner either.
            if (
                $expr->var instanceof Node\Expr\Variable
                && $expr->var->name === 'this'
                && $expr->name instanceof Node\Identifier
            ) {
                return $context->getPropertyBinding($expr->name->toString());
            }

            return null;
        }

        $class = $this->resolveCallbackClass($expr, $context);

        return $class !== null ? TypeBinding::resolved($class) : null;
    }

    /**
     * Class named by a literal: a fully-qualified string or `X::class`.
     */
    private function resolveCallbackClass(?Node\Expr $expr, VisitorContext $context): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            // String literal class names are always fully qualified.
            return ltrim($expr->value, '\\');
        }

        if (!$expr instanceof Node\Expr\ClassConstFetch) {
            return null;
        }

        if (!$expr->class instanceof Node\Name || !$expr->name instanceof Node\Identifier) {
            return null;
        }

        if ($expr->name->toString() !== 'class') {
            return null;
        }

        $className = $expr->class->toString();
        if ($className === 'self' || $className === 'static') {
            return $context->currentClass();
        }

        if ($className === 'parent') {
            return $context->currentParent();
        }

        return $context->resolveClass($className);
    }

    /**
     * @return int[]
     */
    private function callbackArgumentPositions(Node $node): array
    {
        if ($node instanceof Node\Expr\StaticCall) {
            return [0];
        }

        if (!$node instanceof Node\Expr\FuncCall || !$node->name instanceof Node\Name) {
            return [];
        }

        $name = strtolower($node->name->getLast());
        if (in_array($name, self::LAST_ARGUMENT_CALLBACKS, true)) {
            // Callback is the last argument (variadic arrays come first).
            return $node->args === [] ? [] : [count($node->args) - 1];
        }

        return self::CALLBACK_ARGUMENTS[$name] ?? [];
    }
}
