<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;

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
 * never a node. The placeholder is replaced by the real edge, or dropped when the target is
 * not in the project (an edge to an id that is not a node would be a lie in the graph).
 * A target found through the class (`{module}::{Class}` -> first method) is only a guess at
 * which method the caller means, so that edge is `inferred`.
 */
final class CrossLanguageEdgeDetector
{
    /**
     * @param Node[] $nodes
     * @param Edge[] $edges
     * @return Edge[] enriched edges (originals + resolved cross-language edges)
     */
    public function detect(array $nodes, array $edges): array
    {
        $routeIndex  = $this->buildRouteIndex($nodes);
        $importIndex = $this->buildImportIndex($nodes);

        if ($routeIndex === [] && $importIndex['exact'] === [] && $importIndex['firstMethod'] === []) {
            return $edges;
        }

        $resolved = [];
        $kept = [];

        foreach ($edges as $edge) {
            $isImportPlaceholder = $edge->type() === 'import_call' && str_starts_with($edge->to(), 'ts_import:');
            if (!$isImportPlaceholder) {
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
                $matchedNodeId = $importIndex['exact'][$key] ?? null;
                $confidence = $edge->confidence();
                if ($matchedNodeId === null) {
                    $matchedNodeId = $importIndex['firstMethod'][$key] ?? null;
                    $confidence = Edge::INFERRED;
                }
                if ($matchedNodeId !== null && $matchedNodeId !== $edge->from()) {
                    $resolved[] = new Edge($edge->from(), $matchedNodeId, $edge->method(), 'import_call', $confidence);
                }
            }
        }

        return array_merge($kept, $resolved);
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
     * Build import index for TypeScript/JavaScript nodes.
     *
     * `exact`, for top-level exported functions/constants and for each method of a class:
     *   key = "{modulePath}::{symbolName}"  →  nodeId
     *   (a method's modulePath ends with the class: "src.services.UserService::getUser")
     *
     * `firstMethod`, for a class imported by name (`import { UserService }`):
     *   key = "{parentModule}::{ClassName}"  →  first method's nodeId
     *
     * @param Node[] $nodes
     * @return array{exact: array<string, string>, firstMethod: array<string, string>}
     */
    private function buildImportIndex(array $nodes): array
    {
        $index = ['exact' => [], 'firstMethod' => []];

        foreach ($nodes as $node) {
            if (!in_array($node->language(), ['typescript', 'javascript'], true)) {
                continue;
            }

            $id = $node->id();

            // Node ID format: "{language}:{modulePart}::{methodName}"
            $colonPos = strpos($id, ':');
            if ($colonPos === false) {
                continue;
            }
            $rest = substr($id, $colonPos + 1);

            $dcolonPos = strpos($rest, '::');
            if ($dcolonPos === false) {
                continue;
            }

            $modulePart = substr($rest, 0, $dcolonPos); // e.g. "src.services.UserService"
            $methodName = substr($rest, $dcolonPos + 2); // e.g. "getUser"

            // Detect if the last segment of modulePart is a ClassName (starts uppercase)
            $dotPos = strrpos($modulePart, '.');
            if ($dotPos !== false) {
                $lastSegment = substr($modulePart, $dotPos + 1);
                if ($lastSegment !== '' && ctype_upper($lastSegment[0])) {
                    // Class: index by "{parentModule}::{ClassName}" → first method encountered
                    $parentModule = substr($modulePart, 0, $dotPos);
                    $classKey     = $parentModule . '::' . $lastSegment;
                    if (!isset($index['firstMethod'][$classKey])) {
                        $index['firstMethod'][$classKey] = $id;
                    }
                    $index['exact'][$modulePart . '::' . $methodName] ??= $id;
                    continue;
                }
            }

            // Top-level function/const: index by "{modulePart}::{methodName}"
            $index['exact'][$modulePart . '::' . $methodName] = $id;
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
