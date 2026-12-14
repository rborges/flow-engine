<?php

namespace Tests\Integration;

use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Bootstrap\Container;
use PHPUnit\Framework\TestCase;

/**
 * A script repository has no framework decorators: the entrypoint is the module a container runs.
 */
final class PythonScriptEntrypointTest extends TestCase
{
    private string $root;
    private string $originalState;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-script-entry-' . uniqid('', true);
        mkdir($this->root, 0777, true);
        $this->originalState = getenv('FLOW_ENGINE_STATE_DIR') ?: '';
        putenv('FLOW_ENGINE_STATE_DIR=' . $this->root . '/state');

        $this->write('flow-engine.json', '{"version":"1.0","context":{"type":"python"},"scan":{"include":["."],"exclude":["state"],"extensions":["py"]}}');
        $this->write('service.py', "def register(name):\n    return name\n");
        $this->write('worker.py', "from service import register\n\nwhile True:\n    register('tick')\n");
        $this->write('nightly.py', "from service import register\n\nregister('night')\n");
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

    public function test_dockerfile_command_makes_the_script_an_entrypoint_that_calls_into_the_project(): void
    {
        $this->write('Dockerfile', "FROM python:3.12\nCMD [\"python\", \"worker.py\"]\n");

        $flow = $this->analyze();

        $main = $flow->node('python:worker::__main__');
        self::assertNotNull($main);
        self::assertSame('script', $main->metadata()['entrypoint_type'] ?? null);
        self::assertSame(['python:service::register'], $this->callees($flow, 'python:worker::__main__'));
        self::assertNull($flow->node('python:nightly::__main__'));
    }

    public function test_script_run_by_a_container_is_a_cli_entrypoint_of_the_map_with_what_starts_it(): void
    {
        $this->write('Dockerfile', "FROM python:3.12\nCMD [\"python\", \"worker.py\"]\n");
        $this->write('docker-compose.yml', "services:\n  ticker:\n    build: .\n    command: python worker.py\n");

        $main = $this->analyze()->node('python:worker::__main__');
        self::assertNotNull($main);
        self::assertSame(['container_command'], $main->metadata()['evidence'] ?? null);
        self::assertSame(['Dockerfile', 'docker-compose.yml (service ticker)'], $main->metadata()['started_by'] ?? null);

        $builder = new ProjectMapBuilder();
        $entrypoints = array_map(static fn($node): string => $node->id(), $builder->actionableEntrypoints($this->analyze()));
        self::assertContains('python:worker::__main__', $entrypoints);
        self::assertSame('cli', $builder->classifyEntrypoint($main));
    }

    public function test_compose_command_makes_the_script_an_entrypoint(): void
    {
        $this->write('docker-compose.yml', "services:\n  nightly:\n    build: .\n    command: python nightly.py\n");

        $flow = $this->analyze();

        self::assertNotNull($flow->node('python:nightly::__main__'));
        self::assertSame(['python:service::register'], $this->callees($flow, 'python:nightly::__main__'));
        self::assertNull($flow->node('python:worker::__main__'));
    }

    public function test_cached_analysis_follows_a_change_of_the_container_command(): void
    {
        $this->write('Dockerfile', "FROM python:3.12\nCMD [\"python\", \"worker.py\"]\n");
        $first = $this->analyze(useCache: true);
        self::assertNotNull($first->node('python:worker::__main__'));
        self::assertNull($first->node('python:nightly::__main__'));

        // No Python source changed: only the command that runs one of them.
        $this->write('Dockerfile', "FROM python:3.12\nCMD [\"python\", \"nightly.py\"]\n");
        $second = $this->analyze(useCache: true);

        self::assertNull($second->node('python:worker::__main__'));
        self::assertNotNull($second->node('python:nightly::__main__'));
    }

    public function test_command_that_cannot_be_placed_in_the_project_is_an_analysis_warning_not_silence(): void
    {
        $this->write('jobs/other.py', "print('x')\n");
        $this->write('Dockerfile', "FROM python:3.12\nCOPY --from=build /out /app\nWORKDIR /app\nCMD [\"python\", \"worker.py\"]\n");

        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();

        self::assertNull($container->getFlow()->node('python:worker::__main__'));
        $warnings = implode("\n", $container->analysisWarnings());
        self::assertStringContainsString('python worker.py', $warnings);
        self::assertStringContainsString('COPY --from=build', $warnings);
    }

    public function test_workdir_decides_which_script_a_container_runs(): void
    {
        $this->write('jobs/worker.py', "from service import register\n\nregister('job')\n");
        $this->write('Dockerfile', "FROM python:3.12\nCOPY . /app\nWORKDIR /app/jobs\nCMD [\"python\", \"worker.py\"]\n");

        $flow = $this->analyze();

        self::assertNotNull($flow->node('python:jobs.worker::__main__'));
        self::assertNull($flow->node('python:worker::__main__'));
    }

    public function test_a_scan_without_python_does_not_read_dockerfiles(): void
    {
        $this->write('flow-engine.json', '{"version":"1.0","context":{"type":"typescript"},"scan":{"include":["."],"exclude":["state"],"extensions":["ts"]}}');
        $this->write('app.ts', "export function run(): void {}\n");
        $this->write('Dockerfile', "FROM python:3.12\nWORKDIR /app\nCMD [\"python\", \"worker.py\"]\n");

        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();

        self::assertSame([], array_values(array_filter(
            $container->analysisWarnings(),
            static fn(string $warning): bool => str_starts_with($warning, 'Docker:')
        )));
    }

    private function analyze(bool $useCache = false): \FlowEngine\Domain\Contracts\Flow
    {
        $container = new Container($this->root, useCache: $useCache);
        $container->analyzeProject()->execute();

        return $container->getFlow();
    }

    /** @return string[] */
    private function callees(\FlowEngine\Domain\Contracts\Flow $flow, string $from): array
    {
        $callees = [];
        foreach ($flow->edges() as $edge) {
            if ($edge->from() === $from) {
                $callees[] = $edge->to();
            }
        }

        return array_values(array_unique($callees));
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }
}
