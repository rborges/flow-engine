<?php

namespace Tests\Infrastructure\Docker;

use FlowEngine\Infrastructure\Docker\ContainerCommandScripts;
use PHPUnit\Framework\TestCase;

final class ContainerCommandScriptsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/container-command-scripts-' . uniqid();
        mkdir($this->root . '/deploy', 0777, true);
        mkdir($this->root . '/node_modules/pkg', 0777, true);

        file_put_contents($this->root . '/Dockerfile', <<<'DOCKER'
FROM python:3.12
WORKDIR /app
RUN python setup.py install
CMD ["python", "-u", "/app/worker.py"]
DOCKER);
        file_put_contents($this->root . '/deploy/Dockerfile.jobs', <<<'DOCKER'
FROM python:3.12
ENTRYPOINT python -m jobs.nightly \
    --verbose
DOCKER);
        file_put_contents($this->root . '/docker-compose.yml', <<<'YAML'
services:
  poller:
    build: .
    command: python poller.py --interval 5
  web:
    image: nginx
YAML);
        file_put_contents($this->root . '/node_modules/pkg/Dockerfile', "CMD python ignored.py\n");
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function test_finds_scripts_from_dockerfile_and_compose_commands(): void
    {
        $scripts = (new ContainerCommandScripts())->find($this->root);

        $this->assertSame(['Dockerfile'], $scripts['/app/worker.py']);
        $this->assertSame(['deploy/Dockerfile.jobs'], $scripts['deploy/jobs/nightly.py']);
        $this->assertSame(['deploy/Dockerfile.jobs'], $scripts['deploy/jobs/nightly/__main__.py']);
        $this->assertSame(['docker-compose.yml#poller'], $scripts['poller.py']);
        $this->assertArrayNotHasKey('setup.py', $scripts, 'RUN is a build step, not the container command');
        $this->assertArrayNotHasKey('ignored.py', $scripts);
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);

            return;
        }

        if (is_file($path)) {
            unlink($path);
        }
    }
}
