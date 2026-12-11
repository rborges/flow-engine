<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

/**
 * Event registrations, listener handlers and dispatch sites seen in ONE file.
 *
 * Registration and dispatch live in different files, so the visitor cannot build edges:
 * it collects these facts, the per-file cache stores them, and `EventListenerEdgeResolver`
 * joins them after every file was parsed.
 *
 * @internal
 */
final class EventFacts
{
    /**
     * `kind` is `listen` for `Event::listen()` and `property` for `$listen`; `method` is
     * null when the registration names only the class (Laravel then calls `handle`).
     *
     * @var array<int, array{event: string, listener: string, method: ?string, kind: string, seq: int}>
     */
    public array $registrations = [];

    /**
     * Listener methods found by convention: a `handle*`/`__invoke` method of a class under a
     * `Listeners` namespace whose first parameter is typed with the event class.
     *
     * @var array<int, array{event: string, listener: string, method: string, seq: int}>
     */
    public array $handlers = [];

    /** @var array<int, array{from: string, event: string, line: int}> */
    public array $dispatches = [];

    /** @var array<string, array<string, string>> class FQN => property name => type FQN */
    public array $propertyTypes = [];

    /** @var array<string, string> parameter name => type FQN, only inside the current method */
    public array $parameterTypes = [];

    public int $sequence = 0;

    /**
     * Empty arrays are dropped so files without events leave no trace in the cache.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function toArray(): array
    {
        return array_filter([
            'registrations' => $this->registrations,
            'handlers' => $this->handlers,
            'dispatches' => $this->dispatches,
        ], static fn(array $items): bool => $items !== []);
    }
}
