<?php

namespace Tests\Infrastructure\Docker;

use FlowEngine\Infrastructure\Docker\DockerScriptEntrypoints;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DockerScriptEntrypointsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/docker-script-entrypoints-' . uniqid('', true);
        mkdir($this->root, 0777, true);
        foreach (['worker.py', 'jobs/nightly.py', 'pkg/__init__.py', 'pkg/runner.py', 'pkg/app/__main__.py', 'pkg/app/__init__.py'] as $file) {
            $this->write($file, "print('x')\n");
        }
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * @param string[] $expected files relative to the project
     */
    #[DataProvider('dockerfiles')]
    public function test_dockerfile_command_names_the_script(string $dockerfile, array $expected): void
    {
        $this->write('Dockerfile', $dockerfile);

        self::assertSame($this->absolute($expected), $this->files());
    }

    /** @return iterable<string, array{0: string, 1: string[]}> */
    public static function dockerfiles(): iterable
    {
        yield 'exec form' => ["FROM python:3.12\nCMD [\"python\", \"worker.py\"]\n", ['worker.py']];
        yield 'shell form with args' => ["FROM python:3.12\nCMD python3 -u worker.py --fast\n", ['worker.py']];
        yield 'absolute path under WORKDIR' => ["FROM python:3.12\nWORKDIR /srv/app\nCMD [\"python\", \"/srv/app/jobs/nightly.py\"]\n", ['jobs/nightly.py']];
        yield 'absolute path of an unknown COPY destination' => ["FROM python:3.12\nCOPY . /opt/code\nCMD [\"python\", \"/opt/code/worker.py\"]\n", ['worker.py']];
        yield 'dot slash relative' => ["FROM python:3.12\nCMD [\"python\", \"./jobs/nightly.py\"]\n", ['jobs/nightly.py']];
        yield 'module' => ["FROM python:3.12\nCMD [\"python\", \"-m\", \"pkg.runner\"]\n", ['pkg/runner.py']];
        yield 'package with __main__' => ["FROM python:3.12\nENTRYPOINT python -m pkg.app\n", ['pkg/app/__main__.py']];
        yield 'entrypoint plus cmd arguments' => ["FROM python:3.12\nENTRYPOINT [\"python\"]\nCMD [\"worker.py\"]\n", ['worker.py']];
        yield 'shell wrapper' => ["FROM python:3.12\nCMD sh -c \"echo start && python worker.py\"\n", ['worker.py']];
        yield 'continued line' => ["FROM python:3.12\nCMD python \\\n    worker.py\n", ['worker.py']];
        yield 'interpreter options' => ["FROM python:3.12\nCMD [\"python\", \"-W\", \"error\", \"-u\", \"worker.py\"]\n", ['worker.py']];
        yield 'last stage only' => [
            "FROM python:3.12 AS build\nCMD [\"python\", \"worker.py\"]\nFROM python:3.12\nCMD [\"python\", \"jobs/nightly.py\"]\n",
            ['jobs/nightly.py'],
        ];
        yield 'not python' => ["FROM node:22\nCMD [\"node\", \"server.js\"]\n", []];
        yield 'missing file' => ["FROM python:3.12\nCMD [\"python\", \"ghost.py\"]\n", []];
        yield 'inline code' => ["FROM python:3.12\nCMD [\"python\", \"-c\", \"print(1)\"]\n", []];
        yield 'shell form ENTRYPOINT ignores CMD' => ["FROM python:3.12\nENTRYPOINT ./start.sh\nCMD [\"python\", \"worker.py\"]\n", []];
    }

    public function test_compose_service_command_in_string_and_list_forms(): void
    {
        $this->write('docker-compose.yml', <<<'YML'
services:
  worker:
    build: .
    command: python worker.py
  nightly:
    image: python:3.12
    working_dir: /app
    command: ["python", "/app/jobs/nightly.py"]
  runner:
    build:
      context: .
    entrypoint:
      - python
      - -m
      - pkg.runner
  db:
    image: postgres
    command: postgres -c fsync=off
YML);

        self::assertSame($this->absolute(['jobs/nightly.py', 'pkg/runner.py', 'worker.py']), $this->files());
    }

    public function test_compose_service_resolves_the_script_from_its_build_context(): void
    {
        $this->write('deploy/docker-compose.yml', "services:\n  worker:\n    build: ..\n    command: python jobs/nightly.py\n");

        self::assertSame($this->absolute(['jobs/nightly.py']), $this->files());
    }

    public function test_compose_service_uses_the_workdir_of_its_dockerfile(): void
    {
        $this->write('Dockerfile', "FROM python:3.12\nWORKDIR /srv\n");
        $this->write('docker-compose.yml', "services:\n  worker:\n    build: .\n    command: python /srv/worker.py\n");

        self::assertSame($this->absolute(['worker.py']), $this->files());
    }

    public function test_fingerprint_changes_with_the_set_and_is_empty_without_scripts(): void
    {
        self::assertSame('', DockerScriptEntrypoints::fingerprint([]));
        self::assertNotSame(
            DockerScriptEntrypoints::fingerprint(['/a.py']),
            DockerScriptEntrypoints::fingerprint(['/a.py', '/b.py'])
        );
    }

    public function test_project_without_docker_files_has_no_script_entrypoints(): void
    {
        self::assertSame([], $this->files());
    }

    /** @return string[] */
    private function files(): array
    {
        return (new DockerScriptEntrypoints())->pythonFiles($this->root);
    }

    /**
     * @param string[] $relative
     * @return string[]
     */
    private function absolute(array $relative): array
    {
        return array_map(fn(string $path): string => $this->root . '/' . $path, $relative);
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
