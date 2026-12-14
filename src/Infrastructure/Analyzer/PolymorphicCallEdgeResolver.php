<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;

/**
 * `via_interface` edges: a call on an interface or abstract method reaches every implementation.
 *
 * The call stays a `resolved` edge to the declared method; each implementation found through the
 * class hierarchy (`interface_implementation` and `inherits` edges, transitively) gets an
 * `inferred` edge from the same caller, with the method name and line of the call. Inferred edges
 * never count in `fanIn`: they appear as `inferredCallers` and keep the implementation out of
 * `safeToRemove`. Only targets marked `isInterface` or `isAbstract` fan out, so a call on a concrete
 * method (`(new Base())->foo()`, `Base $b; $b->foo()`) never reaches the overrides. An abstract
 * override is skipped (it has no body), and a caller that already has an edge to the
 * implementation gets no second one. Class and method names match case-insensitively, as in PHP.
 */
final class PolymorphicCallEdgeResolver
{
    public const EDGE_TYPE = Edge::VIA_INTERFACE;

    private const CALL_TYPES = ['method_call', 'static_call', 'via_callable'];

    /**
     * @param Node[] $nodes
     * @param Edge[] $edges
     * @return Edge[]
     */
    public function resolve(array $nodes, array $edges): array
    {
        $targets = [];
        $methodsByClass = [];
        foreach ($nodes as $node) {
            $metadata = $node->metadata();
            $isDeclarationOnly = ($metadata['isInterface'] ?? false) || ($metadata['isAbstract'] ?? false);
            if ($isDeclarationOnly) {
                $targets[strtolower($node->id())] = $node;
            }
            if ($node->class() !== '' && $node->method() !== '') {
                $methodsByClass[$this->key($node->class())][strtolower($node->method())] = $isDeclarationOnly ? null : $node;
            }
        }

        if ($targets === []) {
            return [];
        }

        $children = [];
        $existing = [];
        foreach ($edges as $edge) {
            $existing[$edge->from() . ' -> ' . strtolower($edge->to())] = true;
            $parent = $this->parentOf($edge);
            if ($parent !== null) {
                $children[$parent][] = $this->key(substr($edge->from(), 0, -strlen('::__construct')));
            }
        }

        $implementations = [];
        $result = [];
        foreach ($edges as $edge) {
            $target = $targets[strtolower($edge->to())] ?? null;
            if ($target === null || !in_array($edge->type(), self::CALL_TYPES, true)) {
                continue;
            }

            $implementations[$target->id()] ??= $this->implementationsOf($target, $children, $methodsByClass);
            foreach ($implementations[$target->id()] as $implementation) {
                $pair = $edge->from() . ' -> ' . strtolower($implementation);
                if ($edge->from() === $implementation || isset($existing[$pair])) {
                    continue;
                }
                $existing[$pair] = true;
                $result[] = new Edge($edge->from(), $implementation, $edge->method(), self::EDGE_TYPE, Edge::INFERRED, $edge->line());
            }
        }

        return $result;
    }

    /**
     * Normalized parent class of a hierarchy edge (`C::__construct -> P::__parent|__interface`).
     */
    private function parentOf(Edge $edge): ?string
    {
        $suffix = match ($edge->type()) {
            'inherits' => '::__parent',
            'interface_implementation' => '::__interface',
            default => null,
        };
        if ($suffix === null || !str_ends_with($edge->to(), $suffix) || !str_ends_with($edge->from(), '::__construct')) {
            return null;
        }

        return $this->key(substr($edge->to(), 0, -strlen($suffix)));
    }

    /**
     * Concrete methods with the target's name in every descendant of the target's class.
     *
     * @param array<string, string[]> $children
     * @param array<string, array<string, Node|null>> $methodsByClass
     * @return string[] node ids
     */
    private function implementationsOf(Node $target, array $children, array $methodsByClass): array
    {
        $method = strtolower($target->method());
        $queue = $children[$this->key($target->class())] ?? [];
        $seen = [];
        $found = [];
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($seen[$class])) {
                continue;
            }
            $seen[$class] = true;

            $node = $methodsByClass[$class][$method] ?? null;
            if ($node !== null) {
                $found[] = $node->id();
            }
            array_push($queue, ...($children[$class] ?? []));
        }

        return $found;
    }

    private function key(string $class): string
    {
        return strtolower(ltrim($class, '\\'));
    }
}
