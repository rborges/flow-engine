<?php

namespace FlowEngine\Application\UseCase;

use FlowEngine\Application\DTO\BugReportDTO;
use FlowEngine\Domain\Analysis\BugDetector;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Contracts\BugScannerPort;
use FlowEngine\Domain\Contracts\FlowRepository;

/**
 * Orchestrates bug detection: scans files, weights findings, returns a report.
 */
final class AnalyzeBugs
{
    /** @var BugScannerPort[] */
    private array $scanners;

    public function __construct(
        private FlowRepository  $repository,
        BugScannerPort ...$scanners
    ) {
        $this->scanners = $scanners;
    }

    /**
     * INFO findings (see Bug::INFO_TYPES) are never part of `totalBugs`. They are also left out of
     * the `bugs` list unless `$includeInfo` is set or `$type` filters on a type explicitly; their
     * count stays in `bySeverity.INFO` and `infoOmitted` says how many entries the list left out.
     */
    public function execute(int $minScore = 0, string $type = '', bool $includeInfo = false): BugReportDTO
    {
        $flow     = $this->repository->getFlow();
        $metrics  = new MetricsAnalyzer($flow);
        $detector = new BugDetector($flow, $metrics);

        $rawFindings = [];
        foreach ($this->scanners as $scanner) {
            $rawFindings = array_merge($rawFindings, $scanner->scan());
        }

        if ($type !== '') {
            $rawFindings = array_values(
                array_filter($rawFindings, fn(array $f) => $f['type'] === $type)
            );
        }

        $bugs  = $detector->detectBugs($rawFindings, $minScore);
        $stats = $detector->stats($bugs);

        $showInfo = $includeInfo || $type !== '';
        $visible  = $showInfo
            ? $bugs
            : array_values(array_filter($bugs, fn($b) => $b->severity !== 'INFO'));

        $bugsArray = array_map(fn($b) => $b->toArray(), $visible);

        return new BugReportDTO(
            totalBugs:    $stats['totalBugs'],
            criticalBugs: $stats['bySeverity']['CRITICAL'] ?? 0,
            bySeverity:   $stats['bySeverity'],
            byType:       $stats['byType'],
            bugs:         $bugsArray,
            infoOmitted:  count($bugs) - count($visible),
        );
    }
}
