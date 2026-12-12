<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Flow;

/**
 * Version of the node-id format written by the analyzers.
 *
 * Snapshots record it (`analyzerSchemaVersion`) so a baseline saved with another
 * format is rejected instead of reporting every node as removed and added.
 *
 * Increment when the node ID format changes. It is NOT the cache schema version:
 * cache invalidations that leave IDs untouched must not invalidate baselines.
 *
 * '2' = TypeScript IDs with `%2E` and Go IDs with `~path~` (PR #8).
 */
final class NodeIdFormat
{
    public const VERSION = '2';
}
