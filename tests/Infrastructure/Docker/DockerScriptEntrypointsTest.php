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

    /**
     * @param string[] $expected files relative to the project
     */
    #[DataProvider('workdirDockerfiles')]
    public function test_relative_path_and_module_run_from_the_workdir_mapped_through_copy(string $dockerfile, array $expected): void
    {
        $this->write('Dockerfile', $dockerfile);

        $entrypoints = new DockerScriptEntrypoints();

        self::assertSame($this->absolute($expected), $entrypoints->pythonFiles($this->root));
        self::assertSame([], $entrypoints->warnings());
    }

    /** @return iterable<string, array{0: string, 1: string[]}> */
    public static function workdirDockerfiles(): iterable
    {
        yield 'COPY . and a WORKDIR below it' => ["FROM python:3.12\nCOPY . /app\nWORKDIR /app/jobs\nCMD [\"python\", \"nightly.py\"]\n", ['jobs/nightly.py']];
        yield 'COPY of a subdirectory onto the WORKDIR' => ["FROM python:3.12\nCOPY pkg/ /app\nWORKDIR /app\nCMD [\"python\", \"-m\", \"runner\"]\n", ['pkg/runner.py']];
        yield 'module package with __main__' => ["FROM python:3.12\nCOPY pkg /srv/pkg\nWORKDIR /srv\nCMD python -m pkg.app\n", ['pkg/app/__main__.py']];
        yield 'COPY of a single file' => ["FROM python:3.12\nWORKDIR /opt\nCOPY jobs/nightly.py ./run.py\nCMD [\"python\", \"run.py\"]\n", ['jobs/nightly.py']];
        yield 'COPY with flags and the WORKDIR given before it' => ["FROM python:3.12\nWORKDIR /app\nCOPY --chown=1000:1000 jobs ./jobs\nCMD [\"python\", \"jobs/nightly.py\"]\n", ['jobs/nightly.py']];
        yield 'COPY of a file onto the current directory (.)' => ["FROM python:3.12\nWORKDIR /app\nCOPY worker.py .\nCMD [\"python\", \"worker.py\"]\n", ['worker.py']];
        yield 'COPY of a file onto the WORKDIR without a trailing slash' => ["FROM python:3.12\nWORKDIR /app\nCOPY worker.py /app\nCMD [\"python\", \"worker.py\"]\n", ['worker.py']];
        yield 'COPY of a glob onto the WORKDIR' => ["FROM python:3.12\nWORKDIR /app\nCOPY *.py ./\nCMD python worker.py\n", ['worker.py']];
        yield 'COPY of a file onto a directory with a trailing slash' => ["FROM python:3.12\nCOPY jobs/nightly.py /srv/\nWORKDIR /srv\nCMD python nightly.py\n", ['jobs/nightly.py']];
        yield 'a stage the final one starts FROM' => ["FROM python:3.12 AS base\nCOPY . /app\nFROM base\nWORKDIR /app/jobs\nCMD python nightly.py\n", ['jobs/nightly.py']];
    }

    public function test_a_glob_copy_maps_only_the_files_it_matches(): void
    {
        $this->write('Dockerfile', "FROM python:3.12\nWORKDIR /app\nCOPY jobs/*.py ./\nCMD [\"python\", \"worker.py\"]\n");

        $entrypoints = new DockerScriptEntrypoints();

        // worker.py is at the root, outside jobs/*.py: it is not in the image.
        self::assertSame([], $entrypoints->pythonFiles($this->root));
        self::assertCount(1, $entrypoints->warnings());
    }

    public function test_a_file_that_exists_only_at_the_project_root_is_not_a_fallback_when_the_workdir_is_elsewhere(): void
    {
        // worker.py is at the root, the container runs from /app/jobs, which holds nightly.py only.
        $this->write('Dockerfile', "FROM python:3.12\nCOPY . /app\nWORKDIR /app/jobs\nCMD [\"python\", \"worker.py\"]\n");

        $entrypoints = new DockerScriptEntrypoints();

        self::assertSame([], $entrypoints->pythonFiles($this->root));
        self::assertCount(1, $entrypoints->warnings());
        self::assertStringContainsString('Dockerfile', $entrypoints->warnings()[0]);
        self::assertStringContainsString('python worker.py', $entrypoints->warnings()[0]);
        self::assertStringContainsString('/app/jobs', $entrypoints->warnings()[0]);
        self::assertStringContainsString('COPY . -> /app has no such file in the project', $entrypoints->warnings()[0]);
    }

    public function test_copy_from_another_stage_or_a_url_is_not_marked_and_says_why(): void
    {
        $this->write('Dockerfile', "FROM python:3.12 AS build\nFROM python:3.12\nCOPY --from=build /out /app\nWORKDIR /app\nCMD [\"python\", \"worker.py\"]\n");
        $this->write('svc/Dockerfile', "FROM python:3.12\nADD https://example.com/code.tgz /srv\nWORKDIR /srv\nCMD python -m pkg.runner\n");

        $entrypoints = new DockerScriptEntrypoints();

        self::assertSame([], $entrypoints->pythonFiles($this->root));
        $warnings = implode("\n", $entrypoints->warnings());
        self::assertStringContainsString('COPY --from=build (another stage or image)', $warnings);
        self::assertStringContainsString('ADD of a URL', $warnings);
        self::assertStringContainsString('python -m pkg.runner', $warnings);
        self::assertCount(2, $entrypoints->warnings());
    }

    public function test_compose_working_dir_is_mapped_through_the_bind_mount(): void
    {
        $this->write('docker-compose.yml', <<<'YML'
services:
  nightly:
    image: python:3.12
    working_dir: /work
    volumes:
      - ./jobs:/work
      - cache:/var/cache
    command: python nightly.py
YML);

        $entrypoints = new DockerScriptEntrypoints();

        self::assertSame($this->absolute(['jobs/nightly.py']), $entrypoints->pythonFiles($this->root));
        self::assertSame([], $entrypoints->warnings());
    }

    public function test_compose_working_dir_is_mapped_through_the_copy_of_the_build_context(): void
    {
        $this->write('Dockerfile', "FROM python:3.12\nCOPY . /app\n");
        $this->write('docker-compose.yml', "services:\n  nightly:\n    build: .\n    working_dir: /app/jobs\n    command: python nightly.py\n  worker:\n    build: .\n    working_dir: /app/jobs\n    command: python worker.py\n");

        $entrypoints = new DockerScriptEntrypoints();

        self::assertSame($this->absolute(['jobs/nightly.py']), $entrypoints->pythonFiles($this->root));
        self::assertCount(1, $entrypoints->warnings());
        self::assertStringContainsString('(service worker)', $entrypoints->warnings()[0]);
    }

    public function test_dockerfiles_of_python_environments_and_excluded_paths_are_not_read(): void
    {
        $this->write('.venv/lib/site-packages/x/Dockerfile', "FROM python:3.12\nCMD [\"python\", \"worker.py\"]\n");
        $this->write('other/venv/Dockerfile', "FROM python:3.12\nCMD [\"python\", \"worker.py\"]\n");
        $this->write('legacy/Dockerfile', "FROM python:3.12\nCMD [\"python\", \"nightly.py\"]\n");
        $this->write('legacy/nightly.py', "print('x')\n");

        $entrypoints = new DockerScriptEntrypoints();

        self::assertSame($this->absolute(['legacy/nightly.py']), $entrypoints->pythonFiles($this->root));
        self::assertSame([], $entrypoints->pythonFiles($this->root, ['legacy']));
    }

    public function test_fingerprint_changes_with_the_set_and_is_empty_without_scripts(): void
    {
        self::assertSame('', DockerScriptEntrypoints::fingerprint([]));
        self::assertNotSame(
            DockerScriptEntrypoints::fingerprint(['/a.py']),
            DockerScriptEntrypoints::fingerprint(['/a.py', '/b.py'])
        );
    }

    public function test_started_by_names_each_dockerfile_and_compose_service_that_runs_a_script(): void
    {
        $this->write('Dockerfile', "FROM python:3.12\nCMD [\"python\", \"worker.py\"]\n");
        $this->write('docker/Dockerfile', "FROM python:3.12\nENTRYPOINT python -m pkg.runner \\\n    --verbose\n");
        $this->write('svc/docker-compose.yml', <<<'YML'
services:
  poller:
    build:
      context: ..
    command: python ./worker.py --interval 5
  web:
    image: nginx
YML);

        $scripts = new DockerScriptEntrypoints();
        $scripts->pythonFiles($this->root);

        self::assertSame([
            $this->absolute(['pkg/runner.py'])[0] => ['docker/Dockerfile'],
            $this->absolute(['worker.py'])[0] => ['Dockerfile', 'svc/docker-compose.yml (service poller)'],
        ], $scripts->startedBy());
        self::assertNotSame(
            DockerScriptEntrypoints::fingerprint(['/a.py'], ['/a.py' => ['Dockerfile']]),
            DockerScriptEntrypoints::fingerprint(['/a.py'], ['/a.py' => ['docker-compose.yml (service a)']])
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
     * The engine returns realpath() results, with native separators.
     *
     * @param string[] $relative
     * @return string[]
     */
    private function absolute(array $relative): array
    {
        return array_map(fn(string $path): string => str_replace('/', DIRECTORY_SEPARATOR, $this->root . '/' . $path), $relative);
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
