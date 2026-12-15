<?php

namespace Tests\Integration;

use FlowEngine\Application\AppMap\ApplicationMapBuilder;
use FlowEngine\Application\AppMap\ServiceInfo;
use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Bootstrap\Container;
use PHPUnit\Framework\TestCase;

/** The route-qualified ids must survive the per-file cache and the flow snapshot. */
final class PythonSameNameRoutesFlowTest extends TestCase
{
    private string $root;
    private string $originalState;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-same-name-routes-' . uniqid('', true);
        mkdir($this->root, 0777, true);
        $this->originalState = getenv('FLOW_ENGINE_STATE_DIR') ?: '';
        putenv('FLOW_ENGINE_STATE_DIR=' . $this->root . '/state');

        file_put_contents($this->root . '/flow-engine.json', '{"version":"1.0","context":{"type":"python"},"scan":{"include":["."],"exclude":["state"],"extensions":["py"]}}');
        file_put_contents($this->root . '/main.py', <<<'PY'
@app.post("/first")
def handler():
    return 1

@app.post("/second")
def handler():
    return 2
PY);
        file_put_contents($this->root . '/other.py', "def work():\n    return 1\n");
    }

    protected function tearDown(): void
    {
        putenv($this->originalState === '' ? 'FLOW_ENGINE_STATE_DIR' : 'FLOW_ENGINE_STATE_DIR=' . $this->originalState);
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function test_both_routes_reach_the_flow_on_cold_snapshot_and_per_file_cache(): void
    {
        $expected = ['python:main::handler' => '/second', 'python:main@POST:/first::handler' => '/first'];

        self::assertSame($expected, $this->routes(), 'cold');
        self::assertSame($expected, $this->routes(), 'flow snapshot');

        // Changing another file drops the snapshot and reads main.py from the per-file cache.
        file_put_contents($this->root . '/other.py', "def work():\n    return 2\n");
        self::assertSame($expected, $this->routes(), 'per-file cache');
    }

    public function test_both_routes_are_entrypoints_and_appmap_endpoints(): void
    {
        $container = new Container($this->root, useCache: true);
        $container->analyzeProject()->execute();
        $flow = $container->getFlow();

        $entrypoints = array_map(
            static fn($node): string => $node->id(),
            (new ProjectMapBuilder())->actionableEntrypoints($flow)
        );
        self::assertEqualsCanonicalizing(['python:main@POST:/first::handler', 'python:main::handler'], $entrypoints);

        $map = (new ApplicationMapBuilder())->build([new ServiceInfo('svc', $this->root, $flow, [$this->root . '/main.py'])]);
        $handlers = array_column($map['services'][0]['endpoints'], 'handler', 'path');
        ksort($handlers);
        self::assertSame(
            ['/first' => 'python:main@POST:/first::handler', '/second' => 'python:main::handler'],
            $handlers
        );
    }

    /** @return array<string, string> */
    private function routes(): array
    {
        $container = new Container($this->root, useCache: true);
        $container->analyzeProject()->execute();

        $routes = [];
        foreach ($container->getFlow()->nodes() as $node) {
            if (isset($node->metadata()['http_path'])) {
                $routes[$node->id()] = $node->metadata()['http_path'];
            }
        }
        ksort($routes);

        return $routes;
    }
}
