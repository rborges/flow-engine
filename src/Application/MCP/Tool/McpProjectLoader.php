<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\DTO\StalenessReport;
use FlowEngine\Bootstrap\Container;

/** Analyzes the project a tool call points at, reporting progress of a cold analysis. */
final class McpProjectLoader
{
    /** @param \Closure(string, int, int): void $onProgress */
    public function __construct(
        private McpToolArguments $arguments,
        private \Closure $onProgress,
    ) {}

    /**
     * @return array{Container, StalenessReport}
     */
    public function prepare(string $projectPath): array
    {
        $projectPath = $this->arguments->normalizeProjectPath($projectPath);
        $this->arguments->assertProjectPathExists($projectPath);

        $container = new Container($projectPath, true);
        $container->onAnalysisProgress($this->onProgress);
        $stalenessReport = $container->checkStaleness()->execute();
        $container->analyzeProject()->execute();

        return [$container, $stalenessReport];
    }
}
