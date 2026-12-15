<?php

namespace FlowEngine\Infrastructure\Cache;

use FlowEngine\Application\DTO\EdgeDTO;
use FlowEngine\Application\DTO\NodeDTO;
use FlowEngine\Domain\Flow\SymbolDTO;
use FlowEngine\Domain\Contracts\Flow as FlowContract;
use FlowEngine\Domain\Contracts\FlowSnapshotExporterPort;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\SymbolIndex;
use FlowEngine\Domain\Flow\UnresolvedCall;
use FlowEngine\Domain\Node\NodeVisibility;

final class FlowSnapshotSerializer implements FlowSnapshotExporterPort
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(FlowContract $flow): array
    {
        $nodes = array_map(
            fn(Node $node) => NodeDTO::fromNode($node)->toArray(),
            $flow->nodes()
        );

        $edges = array_map(
            fn(Edge $edge) => EdgeDTO::fromEdge($edge)->toArray(),
            $flow->edges()
        );

        $symbols = array_map(
            fn(SymbolDTO $s) => $s->toArray(),
            $flow->symbols()->all()
        );

        $unresolvedCalls = array_map(
            fn(UnresolvedCall $call) => $call->toArray(),
            $flow->unresolvedCalls()
        );

        return [
            'stats' => [
                'nodeCount'   => $flow->nodeCount(),
                'edgeCount'   => $flow->edgeCount(),
                'symbolCount' => $flow->symbols()->count(),
            ],
            'nodes'   => $nodes,
            'edges'   => $edges,
            'symbols' => $symbols,
            'unresolvedCalls' => $unresolvedCalls,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function export(FlowContract $flow): array
    {
        return $this->toArray($flow);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function toFlow(array $data): Flow
    {
        $this->assertValidSnapshot($data);

        $nodes = [];
        $edges = [];

        foreach ($data['nodes'] ?? [] as $nodeData) {
            $class = $nodeData['class'] ?? null;
            $method = $nodeData['method'] ?? null;
            $language = $nodeData['language'] ?? null;
            $id = (string) ($nodeData['id'] ?? '');

            // Só reconstrói a partir do ID quando os campos estão AUSENTES (payload
            // antigo). Uma função global tem classe vazia — e string vazia é falsy —,
            // então testar por falsy aqui corromperia o nó para "func:func:nome\".
            if ($class === null || $method === null) {
                [$class, $method] = explode('::', $id) + ['', ''];

                if ($language === null) {
                    $prefixPos = strpos((string) $class, ':');
                    if ($prefixPos !== false) {
                        $language = substr((string) $class, 0, $prefixPos);
                        $class = substr((string) $class, $prefixPos + 1);
                    }
                }
            }

            if ($language === null) {
                // "func:" e "file:" são prefixos de tipo, não de linguagem.
                if (!str_starts_with($id, 'func:')
                    && !str_starts_with($id, 'file:')
                    && preg_match('/^([a-z]+):/', $id, $m)
                ) {
                    $language = $m[1];
                } else {
                    $language = 'php';
                }
            }

            $metadata = $nodeData['metadata'] ?? null;

            $node = new Node(
                $class,
                $method,
                $nodeData['file'] ?? '',
                $nodeData['line'] ?? null,
                $language,
                $metadata,
                $nodeData['type'] ?? Node::TYPE_METHOD,
                $nodeData['qualifier'] ?? null
            );

            if (!empty($nodeData['visibility'])) {
                $node = $node->withVisibility(
                    new NodeVisibility($nodeData['visibility'])
                );
            }

            $nodes[] = $node;
        }

        foreach ($data['edges'] ?? [] as $edgeData) {
            $edges[] = new Edge(
                $edgeData['from'] ?? '',
                $edgeData['to'] ?? '',
                $edgeData['method'] ?? '',
                $edgeData['type'] ?? 'method_call',
                $edgeData['confidence'] ?? Edge::RESOLVED
            );
        }

        $symbols = [];
        foreach ($data['symbols'] ?? [] as $sd) {
            $symbols[] = new SymbolDTO(
                $sd['id'],
                $sd['name'],
                $sd['kind'],
                $sd['file'],
                $sd['line'],
                $sd['sourceModule'] ?? null
            );
        }

        $unresolvedCalls = array_map(
            static fn(array $call) => UnresolvedCall::fromArray($call),
            $data['unresolvedCalls'] ?? []
        );

        return new Flow($nodes, $edges, new SymbolIndex($symbols), $unresolvedCalls);
    }

    /** @param array<string, mixed> $data */
    private function assertValidSnapshot(array $data): void
    {
        if (
            !is_array($data['stats'] ?? null)
            || !is_array($data['nodes'] ?? null)
            || !is_array($data['edges'] ?? null)
            || !is_array($data['symbols'] ?? null)
            || (array_key_exists('unresolvedCalls', $data) && !is_array($data['unresolvedCalls']))
            || !is_int($data['stats']['nodeCount'] ?? null)
            || !is_int($data['stats']['edgeCount'] ?? null)
            || !is_int($data['stats']['symbolCount'] ?? null)
            || $data['stats']['nodeCount'] !== count($data['nodes'])
            || $data['stats']['edgeCount'] !== count($data['edges'])
            || $data['stats']['symbolCount'] !== count($data['symbols'])
        ) {
            throw new \RuntimeException('Invalid flow cache structure');
        }

        $nodeIds = [];
        foreach ($data['nodes'] as $node) {
            if (
                !$this->hasStringFields($node, ['id', 'class', 'method', 'file', 'visibility', 'language'])
                || !array_key_exists('line', $node)
                || ($node['line'] !== null && !is_int($node['line']))
                || !is_bool($node['isPublic'] ?? null)
                || (isset($node['metadata']) && !is_array($node['metadata']))
                || !in_array($node['visibility'], [NodeVisibility::PUBLIC, NodeVisibility::HIDDEN], true)
                || $node['isPublic'] !== ($node['visibility'] === NodeVisibility::PUBLIC)
                || (isset($node['type']) && !in_array($node['type'], [Node::TYPE_METHOD, Node::TYPE_FUNCTION, Node::TYPE_FILE, Node::TYPE_CLASS], true))
                || (isset($node['qualifier']) && !is_string($node['qualifier']))
                || $node['id'] !== $this->expectedNodeId($node)
                || isset($nodeIds[$node['id']])
            ) {
                throw new \RuntimeException('Invalid flow cache node structure');
            }
            $nodeIds[$node['id']] = true;
        }
        foreach ($data['edges'] as $edge) {
            if (
                !$this->hasStringFields($edge, ['from', 'to', 'method', 'type'])
                || (isset($edge['confidence']) && !in_array($edge['confidence'], [Edge::RESOLVED, Edge::INFERRED], true))
            ) {
                throw new \RuntimeException('Invalid flow cache edge structure');
            }
        }
        foreach ($data['unresolvedCalls'] ?? [] as $call) {
            if (!UnresolvedCall::isValidArray($call)) {
                throw new \RuntimeException('Invalid flow cache unresolved call structure');
            }
        }
        foreach ($data['symbols'] as $symbol) {
            if (
                !$this->hasStringFields($symbol, ['id', 'name', 'kind', 'file'])
                || !is_int($symbol['line'] ?? null)
                || (isset($symbol['sourceModule']) && !is_string($symbol['sourceModule']))
            ) {
                throw new \RuntimeException('Invalid flow cache symbol structure');
            }
        }
    }

    /** @param string[] $fields */
    private function hasStringFields(mixed $value, array $fields): bool
    {
        if (!is_array($value)) {
            return false;
        }
        foreach ($fields as $field) {
            if (!isset($value[$field]) || !is_string($value[$field])) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $node */
    private function expectedNodeId(array $node): string
    {
        return (new Node(
            $node['class'],
            $node['method'],
            $node['file'],
            $node['line'],
            $node['language'],
            null,
            $node['type'] ?? Node::TYPE_METHOD,
            $node['qualifier'] ?? null
        ))->id();
    }
}
