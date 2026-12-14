<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

/**
 * Types the properties a class declares without a type by what the class assigns to them.
 *
 * The scan runs once when the class is entered (like ClassVisitor::declarePropertyTypes), so the
 * answer does not depend on which method comes first in the file:
 *
 * - every assignment `$this->prop = <known type>` in the class gives the same single class:
 *   `resolved`;
 * - the assignments disagree (`Mailer` here, `Logger` there) or one of them is itself `inferred`:
 *   an `inferred` binding with every candidate class;
 * - a property with a declared type is never touched: the declaration always wins.
 *
 * The right-hand side has a known type when it is `new Foo`, a typed parameter, a variable copied
 * from one, the exception of a `catch`, or a property with a declared type. A local variable that
 * is reassigned (assignment, foreach, list(), catch) loses its type, and closures/arrow functions
 * follow the same scope rules as ClosureScopeVisitor.
 *
 * @internal
 */
final class PropertyAssignmentScanner
{
    public static function declare(Node\Stmt\ClassLike $class, VisitorContext $context): void
    {
        $declared = self::declaredPropertyNames($class);

        /** @var array<string, list<TypeBinding>> $assigned */
        $assigned = [];

        foreach ($class->getMethods() as $method) {
            if ($method->stmts === null) {
                continue;
            }

            $scanner = new class ($context, $declared) extends NodeVisitorAbstract {
                /** @var array<string, TypeBinding> */
                private array $locals = [];

                /** @var array<int, array<string, TypeBinding>> */
                private array $scopes = [];

                /** @var array<string, list<TypeBinding>> */
                public array $assigned = [];

                /**
                 * @param array<string, true> $declared
                 */
                public function __construct(
                    private readonly VisitorContext $context,
                    private readonly array $declared
                ) {}

                /**
                 * @param Node\Param[] $params
                 */
                public function bindParameters(array $params): void
                {
                    foreach ($params as $param) {
                        if (!$param->var instanceof Node\Expr\Variable || !is_string($param->var->name)) {
                            continue;
                        }
                        $binding = TypeNodeResolver::resolve($param->type, $this->context);
                        if ($binding !== null) {
                            $this->locals[$param->var->name] = $binding;
                        } else {
                            unset($this->locals[$param->var->name]);
                        }
                    }
                }

                public function enterNode(Node $node)
                {
                    if ($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Function_) {
                        return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                    }

                    if ($node instanceof Node\Expr\Closure) {
                        $this->scopes[] = $this->locals;
                        $imported = [];
                        foreach ($node->uses as $use) {
                            if (is_string($use->var->name) && isset($this->locals[$use->var->name])) {
                                $imported[$use->var->name] = $this->locals[$use->var->name];
                            }
                        }
                        $this->locals = $imported;
                        $this->bindParameters($node->params);
                    } elseif ($node instanceof Node\Expr\ArrowFunction) {
                        $this->scopes[] = $this->locals;
                        $this->bindParameters($node->params);
                    } elseif ($node instanceof Node\Stmt\Foreach_) {
                        $this->forget($node->keyVar);
                        $this->forget($node->valueVar);
                    } elseif ($node instanceof Node\Stmt\Catch_ && $node->var !== null && is_string($node->var->name)) {
                        $binding = CatchTypeResolver::resolve($node, $this->context);
                        if ($binding !== null) {
                            $this->locals[$node->var->name] = $binding;
                        } else {
                            unset($this->locals[$node->var->name]);
                        }
                    }

                    return null;
                }

                public function leaveNode(Node $node)
                {
                    if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
                        $this->locals = array_pop($this->scopes) ?? [];
                    } elseif ($node instanceof Node\Expr\Assign) {
                        $this->assign($node);
                    }

                    return null;
                }

                private function assign(Node\Expr\Assign $assign): void
                {
                    $target = $assign->var;
                    if ($target instanceof Node\Expr\List_ || $target instanceof Node\Expr\Array_) {
                        $this->forget($target);

                        return;
                    }

                    $binding = $this->bindingOf($assign->expr);

                    if ($target instanceof Node\Expr\Variable && is_string($target->name) && $target->name !== 'this') {
                        if ($binding !== null) {
                            $this->locals[$target->name] = $binding;
                        } else {
                            unset($this->locals[$target->name]);
                        }

                        return;
                    }

                    $property = self::thisProperty($target);
                    if ($property !== null && $binding !== null && !isset($this->declared[$property])) {
                        $this->assigned[$property][] = $binding;
                    }
                }

                private function bindingOf(Node\Expr $expr): ?TypeBinding
                {
                    $new = $expr instanceof Node\Expr\NullCoalesce ? $expr->right : $expr;
                    if ($new instanceof Node\Expr\New_ && $new->class instanceof Node\Name) {
                        $name = $new->class->toString();
                        $class = in_array($name, ['self', 'static'], true)
                            ? $this->context->currentClass()
                            : $this->context->resolveClass($name);

                        return $class !== null ? TypeBinding::resolved($class) : null;
                    }

                    if ($expr instanceof Node\Expr\Variable && is_string($expr->name) && $expr->name !== 'this') {
                        return $this->locals[$expr->name] ?? null;
                    }

                    $property = self::thisProperty($expr);

                    return $property !== null && isset($this->declared[$property])
                        ? $this->context->getPropertyBinding($property)
                        : null;
                }

                /**
                 * Every variable bound by a foreach target, `list()` or `[...]` pattern.
                 */
                private function forget(?Node\Expr $target): void
                {
                    if ($target instanceof Node\Expr\Variable && is_string($target->name)) {
                        unset($this->locals[$target->name]);
                    } elseif ($target instanceof Node\Expr\List_ || $target instanceof Node\Expr\Array_) {
                        foreach ($target->items as $item) {
                            $this->forget($item?->value);
                        }
                    }
                }

                private static function thisProperty(Node\Expr $expr): ?string
                {
                    return $expr instanceof Node\Expr\PropertyFetch
                        && $expr->var instanceof Node\Expr\Variable
                        && $expr->var->name === 'this'
                        && $expr->name instanceof Node\Identifier
                            ? $expr->name->toString()
                            : null;
                }
            };

            $scanner->bindParameters($method->params);
            (new NodeTraverser($scanner))->traverse($method->stmts);

            foreach ($scanner->assigned as $property => $bindings) {
                $assigned[$property] ??= [];
                array_push($assigned[$property], ...$bindings);
            }
        }

        foreach ($assigned as $property => $bindings) {
            if ($context->getPropertyBinding($property) === null) {
                $context->setPropertyBinding($property, self::merge($bindings));
            }
        }
    }

    /**
     * One proven class when every assignment agrees; otherwise the union of the candidates, inferred.
     *
     * @param list<TypeBinding> $bindings never empty
     */
    private static function merge(array $bindings): TypeBinding
    {
        $first = $bindings[0];
        $agree = true;
        $classes = [];
        foreach ($bindings as $binding) {
            $agree = $agree && !$binding->inferred && $binding->classes === $first->classes;
            array_push($classes, ...$binding->classes);
        }

        return $agree && !$first->inferred
            ? $first
            : new TypeBinding(array_values(array_unique($classes)), inferred: true);
    }

    /**
     * Properties that carry a declared type (even a builtin one) or are promoted with one.
     *
     * @return array<string, true>
     */
    private static function declaredPropertyNames(Node\Stmt\ClassLike $class): array
    {
        $names = [];
        foreach ($class->getProperties() as $property) {
            if ($property->type === null) {
                continue;
            }
            foreach ($property->props as $item) {
                $names[$item->name->toString()] = true;
            }
        }

        foreach ($class->getMethod('__construct')?->params ?? [] as $param) {
            if ($param->isPromoted() && $param->type !== null && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                $names[$param->var->name] = true;
            }
        }

        return $names;
    }
}
