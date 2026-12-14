<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeIdCodec;
use FlowEngine\Domain\Flow\UnresolvedCall;

/**
 * CrossLanguageEdgeDetector
 *
 * Post-parse step: resolves virtual http_call edges (whose `to` is a virtual ID like
 * "http:GET:/api/users") to real node IDs by matching the URL against nodes that carry
 * http_path metadata (PHP, Go, Python, TypeScript route handlers).
 *
 * Algorithm:
 * 1. Build a route index from all nodes that have `http_path` metadata.
 * 2. For each `http_call` edge, extract the METHOD:path key and look up the index.
 * 3. If a match is found, append a new resolved edge (original virtual edge is kept).
 *
 * `ts_import:` edges are the exception: they are placeholders for a symbol of another file,
 * never a node. The placeholder is replaced by the real edge when the exact symbol exists.
 * When it does not, the placeholder is dropped (an edge to an id that is not a node would be a
 * lie in the graph) and the call becomes an UnresolvedCall, so it is not lost without a trace
 * (method no class of the `extends` chain declares, symbol a barrel file re-exports in a way not followed).
 * A barrel (`export { X } from './x'`, `export * from './x'`, possibly through other barrels) is
 * followed to the declaration; a re-export that reaches more than one node resolves to nothing.
 * The exception is `new X()` (a placeholder to `X::constructor`): instantiating a class that
 * declares no constructor is not a lost call, so it leaves nothing behind.
 * There is no "first method of the class" fallback: it would link the caller to an arbitrary method.
 * A member the named class does not declare is looked up its `extends` chain, and a member called
 * through an interface reaches each implementation as a `via_interface` edge with `inferred`
 * confidence (see TypeScriptTypeHierarchy); `ts_type` pseudo-edges feed that and are dropped.
 */
final class CrossLanguageEdgeDetector
{
    /** Barrel files followed in a row (a barrel re-exporting another barrel). */
    private const MAX_BARREL_DEPTH = 5;

    /**
     * @param Node[] $nodes
     * @param Edge[] $edges
     * @return Edge[] enriched edges (originals + resolved cross-language edges)
     */
    public function detect(array $nodes, array $edges): array
    {
        return $this->detectWithUnresolved($nodes, $edges)['edges'];
    }

    /**
     * Same as detect(), also returning the calls whose `ts_import:` placeholder found no node.
     *
     * @param Node[] $nodes
     * @param Edge[] $edges
     * @return array{edges: Edge[], unresolved: UnresolvedCall[]}
     */
    public function detectWithUnresolved(array $nodes, array $edges): array
    {
        $routeIndex  = $this->buildRouteIndex($nodes);
        $importIndex = $this->buildImportIndex($nodes);
        $reExports   = $this->buildReExportIndex($edges);
        $hierarchy   = new TypeScriptTypeHierarchy($edges, $importIndex, $reExports);

        $resolved = [];
        $kept = [];
        $unresolved = [];
        $nodesById = null;

        foreach ($edges as $edge) {
            $isImportPlaceholder = $edge->type() === 'import_call' && str_starts_with($edge->to(), 'ts_import:');
            if (!$isImportPlaceholder && $edge->type() !== 'ts_reexport' && $edge->type() !== TypeScriptTypeHierarchy::EDGE_TYPE) {
                $kept[] = $edge;
            }

            // HTTP call resolution (existing behaviour)
            if ($routeIndex !== [] && $edge->type() === 'http_call') {
                $to = $edge->to();
                if (str_starts_with($to, 'http:')) {
                    $key           = substr($to, strlen('http:'));
                    $matchedNodeId = $this->matchRoute($key, $routeIndex);
                    if ($matchedNodeId !== null && $matchedNodeId !== $edge->from()) {
                        $resolved[] = new Edge($edge->from(), $matchedNodeId, $edge->method(), 'http_call', $edge->confidence());
                    }
                }
            }

            // TypeScript/JavaScript import resolution
            if ($isImportPlaceholder) {
                $key = substr($edge->to(), strlen('ts_import:'));
                $matchedNodeId = $this->resolveImportKey($key, $importIndex, $reExports);
                if ($matchedNodeId !== null) {
                    if ($matchedNodeId !== $edge->from()) {
                        $resolved[] = new Edge($edge->from(), $matchedNodeId, $edge->method(), 'import_call', $edge->confidence());
                    }
                } elseif (($throughHierarchy = $this->resolveThroughHierarchy($edge, $key, $hierarchy, $importIndex)) !== null) {
                    array_push($resolved, ...$throughHierarchy);
                } else {
                    $nodesById ??= $this->indexById($nodes);
                    $call = self::unresolvedFromPlaceholder($edge, $nodesById[$edge->from()] ?? null);
                    if ($call !== null) {
                        $unresolved[] = $call;
                    }
                }
            }
        }

        return ['edges' => array_merge($kept, $resolved), 'unresolved' => $unresolved];
    }

    /**
     * The node a `{module}::{symbol}` / `{module}.{Class}::{member}` key names, following the barrel
     * files (`export { X } from`, `export * from`) between the importer and the declaration. A
     * re-export that reaches more than one node (a star re-export of two modules declaring the same
     * name) proves nothing, so it resolves to nothing.
     *
     * @param array<string, string> $importIndex
     * @param array{named: array<string, string[]>, star: array<string, string[]>} $reExports
     */
    private function resolveImportKey(string $key, array $importIndex, array $reExports, int $depth = 0): ?string
    {
        if (isset($importIndex[$key])) {
            return $importIndex[$key];
        }
        if ($depth >= self::MAX_BARREL_DEPTH) {
            return null;
        }

        $found = [];
        foreach ($this->throughBarrels($key, $reExports) as $candidate) {
            $id = $this->resolveImportKey($candidate, $importIndex, $reExports, $depth + 1);
            if ($id !== null) {
                $found[$id] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    /**
     * A member no node declares under the type the placeholder names: a method the class inherits
     * (one `import_call` edge to the nearest declaration up the `extends` chain, confidence kept) or
     * a method called through an interface (one `via_interface` edge, `inferred`, per implementation).
     * Null when the type is not a project class or interface, or nothing declares the member.
     *
     * @param array<string, string> $importIndex
     * @return Edge[]|null
     */
    private function resolveThroughHierarchy(Edge $placeholder, string $key, TypeScriptTypeHierarchy $hierarchy, array $importIndex): ?array
    {
        $separator = strrpos($key, '::');
        if ($hierarchy->isEmpty() || $separator === false) {
            return null;
        }
        $member = substr($key, $separator + 2);
        $type = $member === 'constructor' ? null : $hierarchy->resolve(substr($key, 0, $separator));
        if ($type === null) {
            return null;
        }

        $nodeOf = static fn(string $classMember): ?string => $importIndex[$classMember] ?? null;
        $from = $placeholder->from();

        if ($hierarchy->kind($type) === 'class') {
            $target = $hierarchy->methodOf($type, $member, $nodeOf);

            return $target === null ? null : ($target === $from ? [] : [
                new Edge($from, $target, $placeholder->method(), 'import_call', $placeholder->confidence()),
            ]);
        }

        $targets = $hierarchy->implementationsOf($type, $member, $nodeOf);
        if ($targets === []) {
            return null;
        }

        $edges = [];
        foreach ($targets as $target) {
            if ($target !== $from) {
                $edges[] = new Edge($from, $target, $placeholder->method(), Edge::VIA_INTERFACE, Edge::INFERRED);
            }
        }

        return $edges;
    }

    /**
     * The keys `$key` becomes when its module is a barrel re-exporting what it names.
     *
     * @param array{named: array<string, string[]>, star: array<string, string[]>} $reExports
     * @return string[]
     */
    private function throughBarrels(string $key, array $reExports): array
    {
        $separator = strrpos($key, '::');
        if ($separator === false) {
            return [];
        }
        $left = substr($key, 0, $separator);
        $member = substr($key, $separator + 2);

        // The symbol is exported by the barrel itself: `{barrel}::{symbol}`.
        $candidates = [];
        foreach ($reExports['named'][$left . '::' . $member] ?? [] as $target) {
            $candidates[] = $target;
        }
        foreach ($reExports['star'][$left] ?? [] as $targetModule) {
            $candidates[] = $targetModule . '::' . $member;
        }

        // The class is exported by the barrel: `{barrel}.{Class}::{member}`.
        $dot = strrpos($left, '.');
        if ($dot !== false) {
            $module = substr($left, 0, $dot);
            $class = substr($left, $dot + 1);
            foreach ($reExports['named'][$module . '::' . $class] ?? [] as $target) {
                $candidates[] = $this->classKey($target, $member);
            }
            foreach ($reExports['star'][$module] ?? [] as $targetModule) {
                $candidates[] = $targetModule . '.' . $class . '::' . $member;
            }
        }

        return array_values(array_unique($candidates));
    }

    /** `{module}::{Class}` + member => `{module}.{Class}::{member}` */
    private function classKey(string $moduleAndClass, string $member): string
    {
        $separator = strrpos($moduleAndClass, '::');

        return substr($moduleAndClass, 0, $separator) . '.' . substr($moduleAndClass, $separator + 2) . '::' . $member;
    }

    /**
     * Re-exports the parser emitted as `ts_reexport` edges. An `index` module is also reachable by its
     * directory (`./utils` imports `utils/index.ts`).
     *
     * @param Edge[] $edges
     * @return array{named: array<string, string[]>, star: array<string, string[]>}
     */
    private function buildReExportIndex(array $edges): array
    {
        $index = ['named' => [], 'star' => []];

        foreach ($edges as $edge) {
            if ($edge->type() !== 'ts_reexport') {
                continue;
            }

            $from = substr($edge->from(), strlen('ts_reexport:'));
            $to = substr($edge->to(), strlen('ts_reexport:'));
            $separator = strrpos($from, '::');
            if ($separator === false) {
                continue;
            }
            $module = substr($from, 0, $separator);
            $public = substr($from, $separator + 2);

            $modules = [$module];
            if (str_ends_with($module, '.index')) {
                $modules[] = substr($module, 0, -strlen('.index'));
            }

            foreach ($modules as $barrel) {
                if ($public === '*') {
                    $index['star'][$barrel][] = substr($to, 0, (int) strrpos($to, '::'));
                } else {
                    $index['named'][$barrel . '::' . $public][] = $to;
                }
            }
        }

        return $index;
    }

    /**
     * The call a `ts_import:` placeholder stood for, when its target is not a node.
     *
     * Null for `new X()` of a class with no declared constructor (not a lost call) and when the
     * caller node is unknown (nothing to attribute the call to).
     *
     * The `receiver` is the readable module path (decoded with NodeIdCodec), not the source text of the
     * receiver: the placeholder edge does not carry it.
     */
    public static function unresolvedFromPlaceholder(Edge $placeholder, ?Node $caller): ?UnresolvedCall
    {
        $target = substr($placeholder->to(), strlen('ts_import:'));
        $separator = strrpos($target, '::');
        // The placeholder keeps no source text of the receiver, only the encoded module path; decode
        // it so the report shows `src.user.service.UserService`, not `src.user%2Eservice.UserService`.
        $receiver = NodeIdCodec::decodeTypeScriptSegment($separator === false ? $target : substr($target, 0, $separator));
        $member = $separator === false ? $target : substr($target, $separator + 2);

        if ($caller === null || $member === 'constructor') {
            return null;
        }

        return new UnresolvedCall(
            $caller->id(),
            $placeholder->method(),
            $caller->file(),
            $placeholder->line(),
            $receiver,
            $caller->language()
        );
    }

    /**
     * @param Node[] $nodes
     * @return array<string, Node>
     */
    private function indexById(array $nodes): array
    {
        $byId = [];
        foreach ($nodes as $node) {
            $byId[$node->id()] = $node;
        }

        return $byId;
    }

    /**
     * Build route index: "METHOD:/path" => nodeId
     *
     * @param Node[] $nodes
     * @return array<string, string>
     */
    private function buildRouteIndex(array $nodes): array
    {
        $index = [];

        foreach ($nodes as $node) {
            $meta = $node->metadata();
            if ($meta === null) {
                continue;
            }

            $path   = $meta['http_path'] ?? null;
            $method = $meta['http_method'] ?? 'GET';

            if ($path === null || $path === '') {
                continue;
            }

            $key = strtoupper((string) $method) . ':' . $path;
            $index[$key] = $node->id();
        }

        return $index;
    }

    /**
     * Build import index for TypeScript/JavaScript nodes: "{modulePath}::{symbolName}" => nodeId,
     * for top-level exported functions/constants and for each method of a class
     * (a method's modulePath ends with the class: "src.services.UserService::getUser").
     *
     * @param Node[] $nodes
     * @return array<string, string>
     */
    private function buildImportIndex(array $nodes): array
    {
        $index = [];

        foreach ($nodes as $node) {
            if (!in_array($node->language(), ['typescript', 'javascript'], true)) {
                continue;
            }

            // Node ID format: "{language}:{modulePart}::{methodName}"
            $id = $node->id();
            $colonPos = strpos($id, ':');
            if ($colonPos === false) {
                continue;
            }
            $rest = substr($id, $colonPos + 1);

            $dcolonPos = strpos($rest, '::');
            if ($dcolonPos === false) {
                continue;
            }

            // A class method keeps the first declaration (overloads); a top-level symbol the last.
            $modulePart = substr($rest, 0, $dcolonPos);
            $dotPos = strrpos($modulePart, '.');
            $lastSegment = $dotPos === false ? '' : substr($modulePart, $dotPos + 1);
            $isClassMember = $lastSegment !== '' && ctype_upper($lastSegment[0]);
            if ($isClassMember) {
                $index[$rest] ??= $id;
            } else {
                $index[$rest] = $id;
            }

            // `import ... from './sub'` names the directory: a declaration made in `sub/index.ts`
            // (module `src.sub.index`) is also reachable as `src.sub`. A real `sub.ts` wins.
            $moduleOfSymbol = $isClassMember ? substr($modulePart, 0, (int) $dotPos) : $modulePart;
            if (str_ends_with($moduleOfSymbol, '.index') && strlen($moduleOfSymbol) > strlen('.index')) {
                $directory = substr($moduleOfSymbol, 0, -strlen('.index'));
                $index[$directory . substr($rest, strlen($moduleOfSymbol))] ??= $id;
            }
        }

        return $index;
    }

    /**
     * Match a "METHOD:/path" key against the route index.
     * Supports exact match and {param} wildcard matching.
     *
     * @param array<string, string> $routeIndex
     */
    private function matchRoute(string $key, array $routeIndex): ?string
    {
        // Exact match
        if (isset($routeIndex[$key])) {
            return $routeIndex[$key];
        }

        // Wildcard match: replace {param} in route templates with regex [^/]+
        foreach ($routeIndex as $routeKey => $nodeId) {
            if (!str_contains($routeKey, '{')) {
                continue;
            }

            // Replace {param} placeholders BEFORE preg_quote so that the braces
            // are not escaped (preg_quote turns '{' into '\{', which breaks the
            // subsequent replacement).
            $parameterized = preg_replace('/\{[^}]+\}/', '__WILDCARD__', $routeKey);
            if ($parameterized === null) {
                continue;
            }
            $pattern = str_replace('__WILDCARD__', '[^/]+', preg_quote($parameterized, '#'));

            if (preg_match('#^' . $pattern . '$#', $key)) {
                return $nodeId;
            }
        }

        return null;
    }
}
