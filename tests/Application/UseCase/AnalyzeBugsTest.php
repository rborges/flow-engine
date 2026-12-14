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

    public function test_default_report_lists_only_real_bugs_and_counts_missing_return_types_as_info(): void
    {
        $report = $this->useCase()->execute();

        $this->assertSame(1, $report->totalBugs);
        $this->assertSame([Bug::TYPE_PYTHON_MUTABLE_DEFAULT], array_column($report->bugs, 'type'));
        $this->assertSame(3, $report->bySeverity['INFO']);
        $this->assertSame(3, $report->infoOmitted);
    }

    public function test_type_filter_lists_python_missing_return_types_as_info(): void
    {
        $report = $this->useCase()->execute(0, Bug::TYPE_PYTHON_MISSING_RETURN_TYPE);

        $this->assertSame(0, $report->totalBugs);
        $this->assertSame(['INFO', 'INFO'], array_column($report->bugs, 'severity'));
        $this->assertSame(0, $report->infoOmitted);
    }

    public function test_php_missing_return_type_is_info_listed_on_request(): void
    {
        $report = $this->useCase()->execute(0, Bug::TYPE_MISSING_RETURN_TYPE);

        $this->assertSame(0, $report->totalBugs);
        $this->assertSame(['App\\C::c'], array_column($report->bugs, 'nodeId'));
        $this->assertSame('INFO', $report->bugs[0]['severity']);
    }
}
