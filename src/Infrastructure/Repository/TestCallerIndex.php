<?php

namespace FlowEngine\Infrastructure\Repository;

use FlowEngine\Domain\Contracts\FlowRepository;
use FlowEngine\Domain\Contracts\TestCallerSource;
use FlowEngine\Domain\Flow\ProjectRelativePath;

/**
 * Test callers from a second graph built over production + test files: an edge counts when its
 * source node comes from a file outside the production scan. Built on first use, never cached.
 */
final class TestCallerIndex implements TestCallerSource
{
    /** @var array<string, string[]>|null target id => test caller ids */
    private ?array $callers = null;

    /**
     * @param string[] $productionFiles files of the production scan
     */
    public function __construct(
        private FlowRepository $withTests,
        private array $productionFiles,
        private string $rootPath
    ) {
    }

    public function callersOf(string $nodeId): array
    {
        return $this->index()[$nodeId] ?? [];
    }

    /** @return array<string, string[]> */
    private function index(): array
    {
        if ($this->callers !== null) {
            return $this->callers;
        }

        $production = [];
        foreach ($this->productionFiles as $file) {
            $production[$this->key($file)] = true;
        }

        $flow = $this->withTests->getFlow();
        $callers = [];
        foreach ($flow->edges() as $edge) {
            if ($edge->isInferred()) {
                continue;
            }
            $source = $flow->node($edge->from());
            if ($source === null || isset($production[$this->key($source->file())])) {
                continue;
            }
            $callers[$edge->to()][$edge->from()] = true;
        }

        $this->callers = array_map(static function (array $ids): array {
            $ids = array_map('strval', array_keys($ids));
            sort($ids);
            return $ids;
        }, $callers);

        return $this->callers;
    }

    private function key(string $file): string
    {
        $relative = ProjectRelativePath::for($file, $this->rootPath);

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($relative) : $relative;
    }
}
