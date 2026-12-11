#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Prints the caller-recall table for tests/fixtures/recall/*.
 * Exit 1 when a fixture is below its baseline (same rule as CallerRecallTest).
 */

require __DIR__ . '/../vendor/autoload.php';

use Tests\Recall\CallerRecallBenchmark;

$baseline = CallerRecallBenchmark::baseline();
$rows = [];
$failed = false;

foreach (CallerRecallBenchmark::fixtureNames() as $name) {
    $result = CallerRecallBenchmark::measure($name);
    $base = $baseline[$name] ?? null;
    $belowBaseline = $base === null
        || $result['recall'] < $base['recall']
        || count($result['forbidden']) > $base['forbidden']
        || ($result['inferredExpected'] > 0 && $result['inferredRecall'] < ($base['inferred'] ?? 1.0))
        || $result['nodeCount'] === 0
        || $result['targetCount'] === 0
        || $result['unknownIds'] !== [];
    $failed = $failed || $belowBaseline;

    $rows[] = [
        $name,
        (string) $result['expected'],
        (string) $result['found'],
        number_format($result['recall'], 2),
        $base === null ? 'none' : number_format($base['recall'], 2),
        $result['inferredExpected'] === 0
            ? '-'
            : sprintf('%d/%d', $result['inferredFound'], $result['inferredExpected'])
                . ' (' . number_format($result['inferredRecall'], 2) . ', base ' . number_format($base['inferred'] ?? 1.0, 2) . ')',
        (string) count($result['forbidden']) . ($base === null ? '' : '/' . $base['forbidden']),
        $belowBaseline
            ? ($result['unknownIds'] !== [] ? 'FAIL (unknown IDs: ' . implode(', ', $result['unknownIds']) . ')' : 'FAIL')
            : 'ok',
    ];
}

$header = ['fixture', 'expected', 'found', 'recall', 'baseline', 'inferred (found/expected)', 'forbidden (found/allowed)', 'status'];
$widths = array_map('strlen', $header);
foreach ($rows as $row) {
    foreach ($row as $i => $cell) {
        $widths[$i] = max($widths[$i], strlen($cell));
    }
}

$line = static function (array $cells) use ($widths): string {
    $parts = [];
    foreach ($cells as $i => $cell) {
        $parts[] = str_pad($cell, $widths[$i]);
    }

    return '| ' . implode(' | ', $parts) . " |\n";
};

echo $line($header);
echo '|' . implode('|', array_map(static fn(int $w): string => str_repeat('-', $w + 2), $widths)) . "|\n";
foreach ($rows as $row) {
    echo $line($row);
}

exit($failed ? 1 : 0);
