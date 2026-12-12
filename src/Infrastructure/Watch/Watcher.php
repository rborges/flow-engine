<?php

namespace FlowEngine\Infrastructure\Watch;

interface Watcher
{
    /**
     * Blocks until a change event occurs, then returns true.
     */
    public function waitForChange(int $intervalSeconds): bool;

    /**
     * Returns a string describing the watcher implementation.
     */
    public function type(): string;

    /**
     * Drains what the watcher noticed about its own health since the last call:
     * a directory it had to drop, or a failure that makes it unreliable.
     * Nothing is thrown for these; the caller decides how to react and must
     * make the outcome visible.
     *
     * @return array<int, array{kind: 'directory_removed'|'degraded', reason: string, directory?: string, detail?: string}>
     */
    public function drainSignals(): array;
}
