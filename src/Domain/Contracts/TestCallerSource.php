<?php

namespace FlowEngine\Domain\Contracts;

/**
 * Callers of a production node that live in test code (`includeTests`). Kept apart from the
 * production graph, so they never count in fan-in, orphans or hotspots.
 */
interface TestCallerSource
{
    /** @return string[] Ids of test nodes with a proven (non-inferred) edge to `$nodeId` */
    public function callersOf(string $nodeId): array;
}
