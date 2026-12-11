<?php

namespace Tests\Recall;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Flow\Edge;

/**
 * Measures how many hand-written caller expectations the engine finds as
 * `resolved` edges, and which forbidden edges it invents.
 *
 * Callers the engine can only infer from a framework convention (an event dispatch reaching its
 * listener) go in the optional `expected-inferred.json`, measured apart as `inferred`: they never
 * count toward `recall`, which stays "found as resolved".
 *
 * Fixtures live in tests/fixtures/recall/<name>/ (see docs/maintainers/recall-benchmark.md).
 */
final class CallerRecallBenchmark
{
    private const FIXTURE_ROOT = __DIR__ . '/../fixtures/recall';

    /**
     * @return string[] fixture names, sorted
     */
    public static function fixtureNames(): array
    {
        $names = [];
        foreach (scandir(self::FIXTURE_ROOT) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_dir(self::FIXTURE_ROOT . '/' . $entry)) {
                $names[] = $entry;
            }
        }
        sort($names);

        return $names;
    }

    /**
     * Ratchet per fixture: minimum recall (2 decimals) and maximum number of forbidden edges;
     * `inferred` (optional) is the minimum recall of `expected-inferred.json`.
     *
     * @return array<string, array{recall: float, forbidden: int, inferred?: float}>
     */
    public static function baseline(): array
    {
        return self::readJson(self::FIXTURE_ROOT . '/baseline.json');
    }

    /**
     * @return array{expected: int, found: int, recall: float, missing: string[], forbidden: string[], nodeCount: int, targetCount: int, unknownIds: string[], inferredExpected: int, inferredFound: int, inferredRecall: float, inferredMissing: string[]}
     */
    public static function measure(string $fixture): array
    {
        $dir = realpath(self::FIXTURE_ROOT . '/' . $fixture);
        if ($dir === false) {
            throw new \RuntimeException("Recall fixture not found: {$fixture}");
        }

        /** @var array<string, string[]> $expectedCallers */
        $expectedCallers = self::readJson($dir . '/expected-callers.json');
        /** @var array<int, array{from: string, to: string}> $expectedAbsent */
        $expectedAbsent = self::readJson($dir . '/expected-absent.json');

        /** @var array<string, string[]> $expectedInferred */
        $expectedInferred = is_file($dir . '/expected-inferred.json')
            ? self::readJson($dir . '/expected-inferred.json')
            : [];

        $container = new Container($dir, false, false);
        $container->analyzeProject()->execute();

        $flow = $container->getFlow();
        $nodeCount = count($flow->nodes());

        // Every ID named by the expectations must exist as a node: otherwise a recall of 0
        // could mean "fixture not analyzed / typo in ID" instead of "engine missed the caller".
        $unknownIds = [];
        $referencedIds = array_keys($expectedCallers);
        foreach ($expectedCallers as $callers) {
            array_push($referencedIds, ...$callers);
        }
        foreach ($expectedInferred as $target => $callers) {
            $referencedIds[] = $target;
            array_push($referencedIds, ...$callers);
        }
        foreach ($expectedAbsent as $pair) {
            $referencedIds[] = $pair['from'];
        }
        foreach (array_unique($referencedIds) as $id) {
            if ($flow->node($id) === null) {
                $unknownIds[] = $id;
            }
        }

        $resolved = [];
        $inferred = [];
        $all = [];
        foreach ($flow->edges() as $edge) {
            /** @var Edge $edge */
            $all[$edge->from() . ' -> ' . $edge->to()] = true;
            if ($edge->confidence() === Edge::RESOLVED) {
                $resolved[$edge->from() . ' -> ' . $edge->to()] = true;
            } else {
                $inferred[$edge->from() . ' -> ' . $edge->to()] = true;
            }
        }

        $expected = 0;
        $found = 0;
        $missing = [];
        foreach ($expectedCallers as $target => $callers) {
            foreach ($callers as $caller) {
                $expected++;
                $key = $caller . ' -> ' . $target;
                if (isset($resolved[$key])) {
                    $found++;
                } else {
                    $missing[] = $key;
                }
            }
        }

        $inferredExpected = 0;
        $inferredFound = 0;
        $inferredMissing = [];
        foreach ($expectedInferred as $target => $callers) {
            foreach ($callers as $caller) {
                $inferredExpected++;
                $key = $caller . ' -> ' . $target;
                if (isset($inferred[$key])) {
                    $inferredFound++;
                } else {
                    $inferredMissing[] = $key;
                }
            }
        }

        $forbidden = [];
        foreach ($expectedAbsent as $pair) {
            $key = $pair['from'] . ' -> ' . $pair['to'];
            if (isset($all[$key])) {
                $forbidden[] = $key;
            }
        }

        return [
            'expected' => $expected,
            'found' => $found,
            'recall' => $expected === 0 ? 1.0 : round($found / $expected, 2),
            'missing' => $missing,
            'forbidden' => $forbidden,
            'nodeCount' => $nodeCount,
            'targetCount' => count($expectedCallers),
            'unknownIds' => $unknownIds,
            'inferredExpected' => $inferredExpected,
            'inferredFound' => $inferredFound,
            'inferredRecall' => $inferredExpected === 0 ? 1.0 : round($inferredFound / $inferredExpected, 2),
            'inferredMissing' => $inferredMissing,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function readJson(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }
}
