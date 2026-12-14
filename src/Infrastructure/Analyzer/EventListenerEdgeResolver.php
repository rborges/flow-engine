<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;

/**
 * Joins event registrations and dispatch sites, found in different files, into
 * `event_listener` edges: dispatching method -> listener method.
 *
 * The edge is `inferred` (framework convention, not a call in the code) and its `method` is
 * the event name. Edges are emitted per dispatch site, in registration order, so the listeners of
 * one event appear in the order Laravel runs them:
 *
 *  1. listeners discovered by convention (`handle(E $e)` under a `Listeners` namespace);
 *  2. `$listen` of an `*EventServiceProvider`;
 *  3. `Event::listen()` calls;
 *
 * each group by file path, then by position in the file. A listener registered for the same
 * event twice (for instance discovered and listed in `$listen`) counts once, at its first place.
 * No edge is created when the listener method is not a node of the analyzed project, and a
 * registered event nobody dispatches produces no edge.
 */
final class EventListenerEdgeResolver
{
    public const EDGE_TYPE = 'event_listener';

    private const KIND_RANK = ['discovered' => 0, 'property' => 1, 'listen' => 2];

    /**
     * @param array<string, array<string, array<int, array<string, mixed>>>> $eventsByFile file => `events` of its parse result, in scan order
     * @param Node[] $nodes
     * @return Edge[]
     */
    public function resolve(array $eventsByFile, array $nodes): array
    {
        $nodeIds = [];
        foreach ($nodes as $node) {
            $nodeIds[$node->id()] = true;
        }

        $listenersByEvent = $this->orderedListeners($eventsByFile, $nodeIds);
        if ($listenersByEvent === []) {
            return [];
        }

        $edges = [];
        foreach ($eventsByFile as $events) {
            foreach ($events['dispatches'] ?? [] as $dispatch) {
                $key = $this->eventKey($dispatch['event']);
                foreach ($listenersByEvent[$key] ?? [] as $listener) {
                    $id = $dispatch['from'] . ' -> ' . $listener['to'] . ' #' . $key;
                    if (isset($edges[$id]) || $dispatch['from'] === $listener['to']) {
                        continue;
                    }
                    $edges[$id] = new Edge(
                        $dispatch['from'],
                        $listener['to'],
                        $listener['event'],
                        self::EDGE_TYPE,
                        Edge::INFERRED
                    );
                }
            }
        }

        return array_values($edges);
    }

    /**
     * @param array<string, array<string, array<int, array<string, mixed>>>> $eventsByFile
     * @param array<string, true> $nodeIds
     * @return array<string, array<int, array{event: string, to: string}>> event key => listeners in registration order
     */
    private function orderedListeners(array $eventsByFile, array $nodeIds): array
    {
        $registrations = [];
        $fileIndex = 0;
        foreach ($eventsByFile as $events) {
            foreach ($events['registrations'] ?? [] as $registration) {
                $registrations[] = [self::KIND_RANK[$registration['kind']] ?? 2, $fileIndex, $registration['seq'], $registration];
            }
            foreach ($events['handlers'] ?? [] as $handler) {
                $registrations[] = [
                    self::KIND_RANK['discovered'],
                    $fileIndex,
                    $handler['seq'],
                    $handler + ['kind' => 'discovered'],
                ];
            }
            $fileIndex++;
        }

        usort(
            $registrations,
            static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]
        );

        $listeners = [];
        foreach ($registrations as [, , , $registration]) {
            $to = $this->listenerNodeId($registration, $nodeIds);
            if ($to === null) {
                continue;
            }

            $key = $this->eventKey($registration['event']);
            $listeners[$key][$to] ??= ['event' => $registration['event'], 'to' => $to];
        }

        return array_map('array_values', $listeners);
    }

    /**
     * @param array<string, mixed> $registration
     * @param array<string, true> $nodeIds
     */
    private function listenerNodeId(array $registration, array $nodeIds): ?string
    {
        $class = ltrim((string) $registration['listener'], '\\');
        $method = $registration['method'] ?? null;

        // Laravel calls `handle`, or `__invoke` when the listener has no `handle`.
        $candidates = $method !== null ? [$method] : ['handle', '__invoke'];
        foreach ($candidates as $candidate) {
            if (isset($nodeIds[$class . '::' . $candidate])) {
                return $class . '::' . $candidate;
            }
        }

        return null;
    }

    /** Class names are case-insensitive; plain event names (`user.created`) are not, but share the key space harmlessly. */
    private function eventKey(string $event): string
    {
        return strtolower(ltrim($event, '\\'));
    }
}
