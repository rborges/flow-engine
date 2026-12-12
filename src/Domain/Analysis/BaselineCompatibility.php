<?php

namespace FlowEngine\Domain\Analysis;

/**
 * Decides whether a saved snapshot can be compared with the current analysis.
 *
 * Node IDs change format between analyzer schema versions; comparing snapshots
 * across versions would report every node as removed and added.
 */
final class BaselineCompatibility
{
    public const SNAPSHOT_KEY = 'analyzerSchemaVersion';

    /**
     * @param array<string, mixed> $snapshot
     * @return string|null Explanation when the baseline is not comparable, null when it is
     */
    public static function mismatchMessage(string $label, array $snapshot, string $currentVersion): ?string
    {
        $saved = $snapshot[self::SNAPSHOT_KEY] ?? null;

        if (is_string($saved) && $saved === $currentVersion) {
            return null;
        }

        return sprintf(
            'baseline `%s` saved with node-id format `%s`, current `%s`; save it again with `composer gate:baseline`',
            $label,
            is_string($saved) && $saved !== '' ? $saved : 'none',
            $currentVersion
        );
    }

    /**
     * @param array<string, mixed> $snapshot
     * @throws IncompatibleBaselineException
     */
    public static function assertComparable(string $label, array $snapshot, string $currentVersion): void
    {
        $message = self::mismatchMessage($label, $snapshot, $currentVersion);

        if ($message !== null) {
            throw new IncompatibleBaselineException($message);
        }
    }
}
