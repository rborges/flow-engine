<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;

/**
 * Converte a declaração de tipo de um parâmetro ou propriedade em TypeBinding.
 *
 * - `Mailer` e `?Mailer` (e `Mailer|null`): um tipo `resolved`.
 * - `A|B`, `A&B`, `(A&B)|C`: uma classe candidata por tipo de classe, `inferred`.
 *   `Mailer|string` também é `inferred`: o código admite o valor não ser um Mailer.
 * - Tipos builtin (`int`, `string`, `array`, `mixed`, `null`...) são ignorados.
 * - `self`/`static` resolvem para a classe atual; `parent` para a classe pai.
 *
 * @internal
 */
final class TypeNodeResolver
{
    public static function resolve(?Node $type, VisitorContext $context): ?TypeBinding
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof Node\NullableType) {
            return self::resolve($type->type, $context);
        }

        $classes = [];
        $nonClassMembers = 0;
        self::collect($type, $context, $classes, $nonClassMembers);

        $classes = array_values(array_unique($classes));
        if ($classes === []) {
            return null;
        }

        $composite = $type instanceof Node\UnionType || $type instanceof Node\IntersectionType;

        return new TypeBinding($classes, $composite && (count($classes) > 1 || $nonClassMembers > 0));
    }

    /**
     * @param list<string> $classes
     */
    private static function collect(Node $type, VisitorContext $context, array &$classes, int &$nonClassMembers): void
    {
        if ($type instanceof Node\NullableType) {
            self::collect($type->type, $context, $classes, $nonClassMembers);
            return;
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $member) {
                self::collect($member, $context, $classes, $nonClassMembers);
            }
            return;
        }

        $class = self::classOf($type, $context);
        if ($class !== null) {
            $classes[] = $class;
            return;
        }

        // `null` torna o tipo anulável, não incerto: não conta como outro tipo.
        if (!($type instanceof Node\Identifier && strtolower($type->name) === 'null')) {
            $nonClassMembers++;
        }
    }

    private static function classOf(Node $type, VisitorContext $context): ?string
    {
        if (!$type instanceof Node\Name && !$type instanceof Node\Identifier) {
            return null;
        }

        $name = $type instanceof Node\Name ? $type->toString() : $type->name;

        return match (strtolower($name)) {
            'self', 'static' => $context->currentClass(),
            'parent' => $context->currentParent(),
            default => $type instanceof Node\Name\FullyQualified
                ? ltrim($name, '\\')
                : ($type instanceof Node\Name ? $context->resolveClass($name) : null),
        };
    }
}
