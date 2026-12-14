<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;

/**
 * Classes and interfaces of the TS/JS project with their `extends`/`implements`, read from the
 * `ts_type` pseudo-edges the parser emits (an interface declaration, a heritage clause) and from the
 * import index (a class is known by its method nodes), for the members a placeholder names but no
 * node declares:
 *
 * - a method a class inherits resolves to the nearest declaration up the `extends` chain;
 * - a method called through an interface reaches each class that implements it (directly, through
 *   an interface that extends it, or as a subclass of an implementing class).
 *
 * A type key is `<module>.<Name>`, as the importer sees it: a barrel (`export { X } from`,
 * `export * from`) and the `./dir` alias of `dir/index.ts` are followed to the declaration;
 * a key that reaches two declarations resolves to nothing. Only declared heritage counts: a class
 * that matches an interface structurally without `implements` is not an implementation.
 */
final class TypeScriptTypeHierarchy
{
    public const EDGE_TYPE = 'ts_type';

    private const MAX_DEPTH = 10;

    /** @var array<string, string> qualified => 'class'|'interface' */
    private array $kinds = [];

    /** @var array<string, string> `<module>.<Name>` of a declaration in `dir/index.ts` reachable as `dir.<Name>` */
    private array $indexAliases = [];

    /** @var array<string, array<string, string[]>> qualified => 'extends'|'implements' => raw type keys */
    private array $heritage = [];

    /** @var array<string, string[]>|null qualified => resolved parents (extends + implements) */
    private ?array $parents = null;

    /** @var array<string, string[]> interface => classes that implement it */
    private array $implementers = [];

    /**
     * @param Edge[] $edges
     * @param array<string, string> $importIndex `<module>.<Class>::<method>` (and `<module>::<symbol>`) => node id
     * @param array{named: array<string, string[]>, star: array<string, string[]>} $reExports
     */
    public function __construct(array $edges, array $importIndex, private readonly array $reExports)
    {
        foreach ($edges as $edge) {
            if ($edge->type() !== self::EDGE_TYPE) {
                continue;
            }
            $from = substr($edge->from(), strlen(self::EDGE_TYPE) + 1);
            if ($edge->method() === 'interface') {
                $this->declare($from, 'interface');
            } else {
                $this->heritage[$from][$edge->method()][] = substr($edge->to(), strlen(self::EDGE_TYPE) + 1);
            }
        }

        if ($this->heritage === [] && $this->kinds === []) {
            return; // nothing inherits or implements: no lookup can succeed
        }

        foreach (array_keys($this->heritage) as $type) {
            $this->declare($type, 'class');
        }
        foreach ($importIndex as $key => $nodeId) {
            if (!str_ends_with($nodeId, ':' . $key)) {
                continue; // `./dir` alias of a declaration in `dir/index.ts`: declared under its real name
            }
            $left = substr($key, 0, (int) strpos($key, '::'));
            $dot = strrpos($left, '.');
            if ($dot !== false && ctype_upper(substr($left, $dot + 1, 1))) {
                $this->declare($left, 'class');
            }
        }
    }

    /** The first kind wins: an interface declaration over a heritage clause of the same name. */
    private function declare(string $qualified, string $kind): void
    {
        if (isset($this->kinds[$qualified])) {
            return;
        }
        $this->kinds[$qualified] = $kind;
        $dot = strrpos($qualified, '.');
        $module = $dot === false ? '' : substr($qualified, 0, $dot);
        if (str_ends_with($module, '.index')) {
            $this->indexAliases[substr($module, 0, -strlen('.index')) . substr($qualified, (int) $dot)] ??= $qualified;
        }
    }

    public function isEmpty(): bool
    {
        return $this->heritage === [] && array_search('interface', $this->kinds, true) === false;
    }

    /**
     * 'class' or 'interface' of a resolved (qualified) type.
     */
    public function kind(string $qualified): ?string
    {
        return $this->kinds[$qualified] ?? null;
    }

    /**
     * The qualified declaration a type key names, or null.
     */
    public function resolve(string $key, int $depth = 0): ?string
    {
        if (isset($this->kinds[$key])) {
            return $key;
        }
        if (isset($this->indexAliases[$key])) {
            return $this->indexAliases[$key];
        }
        $dot = strrpos($key, '.');
        if ($dot === false || $depth >= self::MAX_DEPTH) {
            return null;
        }
        $module = substr($key, 0, $dot);
        $name = substr($key, $dot + 1);

        $candidates = [];
        foreach ($this->reExports['named'][$module . '::' . $name] ?? [] as $target) {
            $separator = (int) strrpos($target, '::');
            $candidates[] = substr($target, 0, $separator) . '.' . substr($target, $separator + 2);
        }
        foreach ($this->reExports['star'][$module] ?? [] as $targetModule) {
            $candidates[] = $targetModule . '.' . $name;
        }

        $found = [];
        foreach (array_unique($candidates) as $candidate) {
            $resolved = $this->resolve($candidate, $depth + 1);
            if ($resolved !== null) {
                $found[$resolved] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /**
     * Node of `$method` as seen from class `$class`: its own declaration or the nearest one up the
     * `extends` chain. `$nodeOf` maps `<qualified class>::<method>` to a node id.
     *
     * @param callable(string): ?string $nodeOf
     */
    public function methodOf(string $class, string $method, callable $nodeOf): ?string
    {
        $seen = [];
        $current = $class;
        while ($current !== null && !isset($seen[$current]) && count($seen) < self::MAX_DEPTH) {
            $seen[$current] = true;
            $node = $nodeOf($current . '::' . $method);
            if ($node !== null) {
                return $node;
            }
            $current = $this->superclass($current);
        }

        return null;
    }

    /**
     * Nodes of `$method` in every class that implements `$interface`, sorted, without repetition.
     *
     * @param callable(string): ?string $nodeOf
     * @return string[]
     */
    public function implementationsOf(string $interface, string $method, callable $nodeOf): array
    {
        $this->implementers[$interface] ??= array_values(array_filter(
            array_keys($this->kinds, 'class', true),
            fn(string $class): bool => $this->reaches($class, $interface)
        ));

        $nodes = [];
        foreach ($this->implementers[$interface] as $class) {
            $node = $this->methodOf($class, $method, $nodeOf);
            if ($node !== null) {
                $nodes[$node] = true;
            }
        }
        $nodes = array_keys($nodes);
        sort($nodes);

        return $nodes;
    }

    private function superclass(string $class): ?string
    {
        if (($this->kinds[$class] ?? null) !== 'class') {
            return null;
        }
        $raw = $this->heritage[$class]['extends'][0] ?? null;
        $parent = $raw === null ? null : $this->resolve($raw);

        return $parent !== null && $this->kinds[$parent] === 'class' ? $parent : null;
    }

    /**
     * Whether `$type` reaches `$target` through `extends`/`implements`, transitively.
     */
    private function reaches(string $type, string $target): bool
    {
        $pending = [$type];
        $seen = [];
        while ($pending !== []) {
            $current = array_pop($pending);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            foreach ($this->parentsOf($current) as $parent) {
                if ($parent === $target) {
                    return true;
                }
                $pending[] = $parent;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    private function parentsOf(string $type): array
    {
        if ($this->parents === null) {
            $this->parents = [];
            foreach ($this->heritage as $qualified => $clauses) {
                foreach ([...($clauses['extends'] ?? []), ...($clauses['implements'] ?? [])] as $raw) {
                    $parent = $this->resolve($raw);
                    if ($parent !== null && $parent !== $qualified) {
                        $this->parents[$qualified][] = $parent;
                    }
                }
            }
        }

        return $this->parents[$type] ?? [];
    }
}
