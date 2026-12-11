<?php

namespace Tests\Recall;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ratchet for caller precision: recall may only go up, forbidden edges only down.
 *
 * Lower the numbers in tests/fixtures/recall/baseline.json never; raise recall (or lower
 * forbidden) when an engine change improves a fixture.
 */
final class CallerRecallTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function fixtures(): iterable
    {
        foreach (CallerRecallBenchmark::fixtureNames() as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('fixtures')]
    public function test_recall_does_not_drop_and_forbidden_edges_do_not_grow(string $fixture): void
    {
        $baseline = CallerRecallBenchmark::baseline();
        self::assertArrayHasKey($fixture, $baseline, "Fixture {$fixture} has no entry in tests/fixtures/recall/baseline.json");

        $result = CallerRecallBenchmark::measure($fixture);

        self::assertGreaterThan(0, $result['nodeCount'], "Fixture {$fixture} produced no nodes: it was not analyzed");
        self::assertGreaterThan(0, $result['targetCount'], "Fixture {$fixture}: expected-callers.json has no targets");
        self::assertSame(
            [],
            $result['unknownIds'],
            sprintf(
                "Fixture %s references IDs that are not nodes of the analyzed flow:\n  %s",
                $fixture,
                implode("\n  ", $result['unknownIds'])
            )
        );

        self::assertGreaterThanOrEqual(
            $baseline[$fixture]['recall'],
            $result['recall'],
            sprintf(
                "Recall of %s dropped to %.2f (baseline %.2f). Missing:\n  %s",
                $fixture,
                $result['recall'],
                $baseline[$fixture]['recall'],
                implode("\n  ", $result['missing'])
            )
        );

        if ($result['inferredExpected'] > 0) {
            self::assertArrayHasKey(
                'inferred',
                $baseline[$fixture],
                "Fixture {$fixture} has expected-inferred.json but no `inferred` entry in baseline.json"
            );
            self::assertGreaterThanOrEqual(
                $baseline[$fixture]['inferred'],
                $result['inferredRecall'],
                sprintf(
                    "Inferred recall of %s dropped to %.2f (baseline %.2f). Missing:\n  %s",
                    $fixture,
                    $result['inferredRecall'],
                    $baseline[$fixture]['inferred'],
                    implode("\n  ", $result['inferredMissing'])
                )
            );
        }

        self::assertLessThanOrEqual(
            $baseline[$fixture]['forbidden'],
            count($result['forbidden']),
            sprintf(
                "Forbidden edges in %s (baseline allows %d):\n  %s",
                $fixture,
                $baseline[$fixture]['forbidden'],
                implode("\n  ", $result['forbidden'])
            )
        );
    }

    public function test_every_fixture_has_expectations_and_a_baseline_entry(): void
    {
        $names = CallerRecallBenchmark::fixtureNames();
        self::assertNotSame([], $names);
        self::assertSame($names, array_keys(CallerRecallBenchmark::baseline()));
    }
}
