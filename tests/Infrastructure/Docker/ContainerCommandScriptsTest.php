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
        foreach (['deploy', 'docker', 'svc', 'examples', 'node_modules/pkg'] as $dir) {
            mkdir($this->root . '/' . $dir, 0777, true);
        }

        file_put_contents($this->root . '/Dockerfile', <<<'DOCKER'
FROM python:3.12
WORKDIR /app
RUN python setup.py install
CMD ["python", "-u", "/app/worker.py"]
DOCKER);
        file_put_contents($this->root . '/docker/Dockerfile', <<<'DOCKER'
FROM python:3.12
ENTRYPOINT python -m app.worker \
    --verbose
DOCKER);
        file_put_contents($this->root . '/svc/docker-compose.yml', <<<'YAML'
services:
  poller:
    build:
      context: ..
    command: python ./poller.py --interval 5
  local:
    build: .
    command: ["python", "main.py"]
  web:
    image: nginx
YAML);
        file_put_contents($this->root . '/examples/Dockerfile', "CMD python example.py\n");
        file_put_contents($this->root . '/node_modules/pkg/Dockerfile', "CMD python ignored.py\n");
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function test_lists_each_script_from_its_build_context_first_then_as_written(): void
    {
        $found = (new ContainerCommandScripts())->find($this->root, ['examples']);
        $bySource = [];
        foreach ($found as $entry) {
            $bySource[$entry['source']][] = $entry['paths'];
        }

        $this->assertSame([['/app/worker.py']], $bySource['Dockerfile']);
        $this->assertSame(
            [['docker/app/worker.py', 'app/worker.py'], ['docker/app/worker/__main__.py', 'app/worker/__main__.py']],
            $bySource['docker/Dockerfile']
        );
        $this->assertSame([['poller.py']], $bySource['svc/docker-compose.yml#poller']);
        $this->assertSame([['svc/main.py', 'main.py']], $bySource['svc/docker-compose.yml#local']);
        $this->assertArrayNotHasKey('examples/Dockerfile', $bySource, 'excluded in flow-engine.json');
        $this->assertArrayNotHasKey('node_modules/pkg/Dockerfile', $bySource);
        $this->assertCount(5, $found, 'RUN is a build step, not the container command');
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
