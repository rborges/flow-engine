<?php

namespace Tests\Application\UseCase;

use FlowEngine\Application\UseCase\AnalyzeBugs;
use FlowEngine\Domain\Analysis\Bug;
use FlowEngine\Domain\Contracts\BugScannerPort;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryFlowRepository;

final class AnalyzeBugsTest extends TestCase
{
    private function useCase(): AnalyzeBugs
    {
        $scanner = new class implements BugScannerPort {
            public function scan(): array
            {
                $finding = fn(string $node, string $type) => [
                    'nodeId' => $node, 'type' => $type, 'description' => 'd',
                    'confidence' => 0.9, 'file' => 'f', 'line' => 1,
                ];

                return [
                    $finding('python:m::a', Bug::TYPE_PYTHON_MISSING_RETURN_TYPE),
                    $finding('python:m::b', Bug::TYPE_PYTHON_MISSING_RETURN_TYPE),
                    $finding('App\\C::c', Bug::TYPE_MISSING_RETURN_TYPE),
                    $finding('python:m::d', Bug::TYPE_PYTHON_MUTABLE_DEFAULT),
                ];
            }
        };

        return new AnalyzeBugs(new InMemoryFlowRepository(), $scanner);
    }

    public function test_default_report_leaves_out_missing_return_types(): void
    {
        $report = $this->useCase()->execute();

        $this->assertSame(1, $report->totalBugs);
        $this->assertSame([Bug::TYPE_PYTHON_MUTABLE_DEFAULT], array_column($report->bugs, 'type'));
        $this->assertSame([Bug::TYPE_PYTHON_MUTABLE_DEFAULT => 1], $report->byType);
        $this->assertSame(0, $report->bySeverity['INFO']);
    }

    public function test_type_filter_lists_missing_return_types_as_info(): void
    {
        $report = $this->useCase()->execute(0, Bug::TYPE_PYTHON_MISSING_RETURN_TYPE);

        $this->assertSame(0, $report->totalBugs);
        $this->assertCount(2, $report->bugs);
        $this->assertSame(['INFO', 'INFO'], array_column($report->bugs, 'severity'));
        $this->assertSame(2, $report->bySeverity['INFO']);
    }

    public function test_php_missing_return_type_is_opt_in_too(): void
    {
        $report = $this->useCase()->execute(0, Bug::TYPE_MISSING_RETURN_TYPE);

        $this->assertSame(['App\\C::c'], array_column($report->bugs, 'nodeId'));
        $this->assertSame('INFO', $report->bugs[0]['severity']);
    }
}
