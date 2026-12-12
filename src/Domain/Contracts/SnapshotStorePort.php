<?php

namespace FlowEngine\Domain\Contracts;

interface SnapshotStorePort
{
    public function save(string $label, array $reports): void;

    public function load(string $label): array;

    public function exists(string $label): bool;

    /**
     * Node-id/analyzer format version of the running engine; saved snapshots must carry it.
     */
    public function analyzerSchemaVersion(): string;
}
