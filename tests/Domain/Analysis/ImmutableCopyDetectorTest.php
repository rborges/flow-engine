<?php

namespace Tests\Domain\Analysis;

use FlowEngine\Domain\Analysis\ImmutableCopyDetector;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class ImmutableCopyDetectorTest extends TestCase
{
    private const CLS = 'App\\Domain\\Product';

    /**
     * @param list<Edge> $edges
     * @param list<string> $methods
     */
    private function detector(array $methods, array $edges): ImmutableCopyDetector
    {
        $nodes = array_map(fn(string $m) => new Node(self::CLS, $m, __FILE__, 1), $methods);
        $nodes[] = new Node('App\\Support\\Clock', 'now', __FILE__, 1);

        return new ImmutableCopyDetector(new Flow($nodes, $edges));
    }

    /** @return list<Edge> */
    private function copyEdges(string $method, string $constructorTarget): array
    {
        $from = self::CLS . '::' . $method;
        $edges = [new Edge($from, $constructorTarget, 'new', 'direct_instantiation')];
        foreach (['id', 'name', 'price', 'deletedAt'] as $field) {
            $edges[] = new Edge($from, self::CLS . '::$' . $field, '$' . $field, 'property_access');
        }
        $edges[] = new Edge($from, self::CLS . '::name', 'name', 'method_call');

        return $edges;
    }

    public function test_with_method_that_only_rebuilds_its_own_class_is_an_immutable_copy(): void
    {
        $detector = $this->detector(
            ['__construct', 'name', 'withPrice'],
            $this->copyEdges('withPrice', self::CLS . '::__construct')
        );

        $this->assertTrue($detector->isImmutableCopy(self::CLS . '::withPrice'));
    }

    public function test_without_method_built_with_new_static_is_an_immutable_copy(): void
    {
        // `new static(...)`/`new self(...)` reach the graph as `<Namespace>\static::__construct`.
        $detector = $this->detector(
            ['__construct', 'name', 'withoutDeletedAt'],
            $this->copyEdges('withoutDeletedAt', 'App\\Domain\\static::__construct')
        );

        $this->assertTrue($detector->isImmutableCopy(self::CLS . '::withoutDeletedAt'));
    }

    public function test_method_outside_the_with_prefix_is_not_an_immutable_copy(): void
    {
        $detector = $this->detector(
            ['__construct', 'name', 'withdraw', 'copy'],
            array_merge(
                $this->copyEdges('withdraw', self::CLS . '::__construct'),
                $this->copyEdges('copy', self::CLS . '::__construct')
            )
        );

        $this->assertFalse($detector->isImmutableCopy(self::CLS . '::withdraw'));
        $this->assertFalse($detector->isImmutableCopy(self::CLS . '::copy'));
    }

    public function test_wither_that_calls_another_class_is_not_an_immutable_copy(): void
    {
        $from = self::CLS . '::withUpdatedAt';
        $edges = $this->copyEdges('withUpdatedAt', self::CLS . '::__construct');
        $edges[] = new Edge($from, 'App\\Support\\Clock::now', 'now', 'static_call');

        $detector = $this->detector(['__construct', 'name', 'withUpdatedAt'], $edges);

        $this->assertFalse($detector->isImmutableCopy($from));
    }

    public function test_wither_that_builds_another_class_is_not_an_immutable_copy(): void
    {
        $detector = $this->detector(
            ['__construct', 'name', 'withPrice'],
            $this->copyEdges('withPrice', 'App\\Domain\\Invoice::__construct')
        );

        $this->assertFalse($detector->isImmutableCopy(self::CLS . '::withPrice'));
    }

    public function test_wither_without_instantiation_is_not_an_immutable_copy(): void
    {
        $from = self::CLS . '::withPrice';
        $detector = $this->detector(
            ['withPrice'],
            [new Edge($from, self::CLS . '::$price', '$price', 'property_access')]
        );

        $this->assertFalse($detector->isImmutableCopy($from));
        $this->assertFalse($detector->isImmutableCopy('Unknown::withX'));
    }
}
