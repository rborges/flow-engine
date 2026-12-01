<?php

namespace Tests\Application\UseCase;

use FlowEngine\Application\DTO\ArchitectureReportDTO;
use FlowEngine\Application\DTO\ComplexityReportDTO;
use FlowEngine\Application\DTO\CycleReportDTO;
use FlowEngine\Application\DTO\MetricsReportDTO;
use FlowEngine\Application\DTO\OrphanReportDTO;
use FlowEngine\Application\UseCase\AnalyzeArchitecture;
use FlowEngine\Application\UseCase\AnalyzeComplexity;
use FlowEngine\Application\UseCase\AnalyzeCycles;
use FlowEngine\Application\UseCase\AnalyzeMetrics;
use FlowEngine\Application\UseCase\AnalyzeOrphans;
use FlowEngine\Domain\Contracts\FlowRepository;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class AnalyzeReportsTest extends TestCase
{
    private function repositoryWithFlow(Flow $flow): FlowRepository
    {
        $repository = $this->createStub(FlowRepository::class);
        $repository->method('getFlow')->willReturn($flow);
        return $repository;
    }

    public function test_analyze_complexity_returns_dto(): void
    {
        $useCase = new AnalyzeComplexity($this->repositoryWithFlow(new Flow([], [])));
        $result = $useCase->execute();

        $this->assertInstanceOf(ComplexityReportDTO::class, $result);
    }

    public function test_analyze_cycles_returns_dto(): void
    {
        $useCase = new AnalyzeCycles($this->repositoryWithFlow(new Flow([], [])));
        $result = $useCase->execute();

        $this->assertInstanceOf(CycleReportDTO::class, $result);
    }

    public function test_analyze_architecture_returns_dto(): void
    {
        $useCase = new AnalyzeArchitecture($this->repositoryWithFlow(new Flow([], [])));
        $result = $useCase->execute();

        $this->assertInstanceOf(ArchitectureReportDTO::class, $result);
    }

    public function test_analyze_architecture_without_classified_nodes_is_not_evaluated(): void
    {
        $flow = new Flow([new Node('Scripts\\Job', 'run', 'job.php', 1)], []);
        $result = (new AnalyzeArchitecture($this->repositoryWithFlow($flow)))->execute()->toArray();

        $this->assertFalse($result['isClean']);
        $this->assertSame('not_evaluated', $result['status']);
        $this->assertStringContainsString('None of the 1 nodes', $result['reason']);
        $this->assertSame(0, $result['totalViolations']);
    }

    public function test_analyze_architecture_with_classified_nodes_is_clean(): void
    {
        $flow = new Flow([new Node('App\\Domain\\Order', 'total', 'Order.php', 1)], []);
        $result = (new AnalyzeArchitecture($this->repositoryWithFlow($flow)))->execute()->toArray();

        $this->assertTrue($result['isClean']);
        $this->assertSame('clean', $result['status']);
        $this->assertNull($result['reason']);
    }

    public function test_analyze_metrics_returns_dto(): void
    {
        $useCase = new AnalyzeMetrics($this->repositoryWithFlow(new Flow([], [])));
        $result = $useCase->execute();

        $this->assertInstanceOf(MetricsReportDTO::class, $result);
    }

    public function test_analyze_orphans_returns_dto(): void
    {
        $useCase = new AnalyzeOrphans($this->repositoryWithFlow(new Flow([], [])));
        $result = $useCase->execute();

        $this->assertInstanceOf(OrphanReportDTO::class, $result);
    }
}
