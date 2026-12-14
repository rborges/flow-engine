<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;

/**
 * Type of the variable of a `catch`: `catch (FooException $e)` types `$e` as FooException.
 * `catch (A | B $e)` has two candidate classes, so the binding is `inferred`.
 *
 * @internal
 */
final class CatchTypeResolver
{
    public static function resolve(Node\Stmt\Catch_ $catch, VisitorContext $context): ?TypeBinding
    {
        $classes = [];
        foreach ($catch->types as $type) {
            // `\RuntimeException` is global even inside a namespace; toString() drops the backslash.
            $classes[] = $type instanceof Node\Name\FullyQualified
                ? $type->toString()
                : $context->resolveClass($type->toString());
        }
        $classes = array_values(array_unique($classes));

        if ($classes === []) {
            return null;
        }

        return new TypeBinding($classes, inferred: count($classes) > 1);
    }
}
