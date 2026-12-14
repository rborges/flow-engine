<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\Flow;

/**
 * Listeners of the same event, read from the `event_listener` edges.
 *
 * An edge's `method` is the event name and edges are emitted in registration order, so the first
 * appearance of a listener among the edges of an event is its place in the order the framework runs.
 * Only events with a dispatch site have edges; a listener of an event nobody dispatches is not here.
 */
final class EventListeners
{
    public const EDGE_TYPE = 'event_listener';

    /** @var array<string, string[]>|null event name => listener node ids in registration order */
    private ?array $listenersByEvent = null;

    public function __construct(private readonly Flow $flow)
    {
    }

    /**
     * For each event the node listens to: its own order and the other listeners of that event.
     * Empty when the node is not the target of an `event_listener` edge.
     *
     * @return array<int, array{event: string, order: int, listeners: array<int, array{nodeId: string, order: int}>}>
     */
    public function siblings(string $nodeId): array
    {
        $siblings = [];

        foreach ($this->listenersByEvent() as $event => $listeners) {
            $position = array_search($nodeId, $listeners, true);
            if ($position === false) {
                continue;
            }

            $others = [];
            foreach ($listeners as $index => $listener) {
                if ($listener !== $nodeId) {
                    $others[] = ['nodeId' => $listener, 'order' => $index + 1];
                }
            }

            $siblings[] = ['event' => (string) $event, 'order' => $position + 1, 'listeners' => $others];
        }

        return $siblings;
    }

    /**
     * @return array<string, string[]>
     */
    private function listenersByEvent(): array
    {
        if ($this->listenersByEvent !== null) {
            return $this->listenersByEvent;
        }

        $byEvent = [];
        foreach ($this->flow->edges() as $edge) {
            if ($edge->type() === self::EDGE_TYPE) {
                $byEvent[$edge->method()][$edge->to()] = true;
            }
        }

        return $this->listenersByEvent = array_map('array_keys', $byEvent);
    }
}
