<?php

namespace Tests\Infrastructure\Infra;

use FlowEngine\Infrastructure\Infra\ScriptTopologyAnalyzer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ScriptTopologyAnalyzerTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDirectory($this->tmpDir);
        }
    }

    public function test_docker_compose_file_references_keep_directory_prefix(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flow-engine-script-topology-' . uniqid('', true);
        $this->tmpDir = $base;
        mkdir($base . DIRECTORY_SEPARATOR . 'deploy', 0777, true);
        if (function_exists('symlink')) {
            @symlink($base, $base . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'loop');
        }

        file_put_contents($base . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'docker-compose.yml', <<<YAML
services:
  app:
    image: nginx:1.27
YAML);
        file_put_contents($base . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'compose.override.yml', <<<YAML
services:
  worker:
    image: alpine:3.20
YAML);
        file_put_contents($base . DIRECTORY_SEPARATOR . 'deploy.sh', <<<SH
#!/bin/bash
set -e
docker compose -f deploy/docker-compose.yml -f deploy/compose.override.yml up -d
systemctl restart app.service
systemctl reload worker.service
SH);

        $result = (new ScriptTopologyAnalyzer())->analyze($base, 'full');

        $this->assertCount(1, $result['scripts']);
        $this->assertSame(['deploy/docker-compose.yml', 'deploy/compose.override.yml'], $result['scripts'][0]['composeFiles']);
        $this->assertSame(['app.service', 'worker.service'], $result['scripts'][0]['systemctlTargets']);
        $this->assertContains('compose:deploy/docker-compose.yml', array_column($result['edges'], 'to'));
        $this->assertContains('compose:deploy/compose.override.yml', array_column($result['edges'], 'to'));
        $this->assertNotContains('loop/deploy.sh', array_column($result['scripts'], 'relativePath'));
    }

    public function test_crontab_entries_expose_schedule_command_and_resolved_script(): void
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flow-engine-script-topology-' . uniqid('', true);
        $this->tmpDir = $base;
        mkdir($base . DIRECTORY_SEPARATOR . 'scripts', 0777, true);
        mkdir($base . DIRECTORY_SEPARATOR . 'deploy', 0777, true);
        file_put_contents($base . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'backup.sh', "#!/bin/bash\n");
        file_put_contents($base . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'report.py', "print(1)\n");
        file_put_contents($base . DIRECTORY_SEPARATOR . 'artisan', "<?php\n");
        file_put_contents($base . DIRECTORY_SEPARATOR . 'deploy' . DIRECTORY_SEPARATOR . 'app.crontab', <<<CRON
# backups
SHELL=/bin/bash
MAILTO=""
*/15 2-4 * * 1-5 /opt/app/scripts/backup.sh >> /var/log/backup.log 2>&1
@daily cd /opt/app && python3 scripts/report.py --full
0 * * * * cd /var/www && php artisan schedule:run
30 1 * * * /usr/bin/certbot renew
not a cron line
CRON);

        $result = (new ScriptTopologyAnalyzer())->analyze($base, 'full');

        $crontab = array_values(array_filter($result['scripts'], static fn (array $s): bool => $s['kind'] === 'cron'))[0];
        $entries = $crontab['cronEntries'];

        $this->assertCount(4, $entries);
        $this->assertSame([
            'line' => 4,
            'schedule' => '*/15 2-4 * * 1-5',
            'fields' => ['minute' => '*/15', 'hour' => '2-4', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '1-5'],
            'command' => '/opt/app/scripts/backup.sh >> /var/log/backup.log 2>&1',
            'resolvedPath' => 'scripts/backup.sh',
            'resolvedNode' => 'script:scripts/backup.sh',
        ], $entries[0]);
        $this->assertSame('@daily', $entries[1]['schedule']);
        $this->assertNull($entries[1]['fields']);
        $this->assertSame('scripts/report.py', $entries[1]['resolvedPath']);
        $this->assertNull($entries[1]['resolvedNode']);
        $this->assertSame('artisan', $entries[2]['resolvedPath']);
        $this->assertSame('/usr/bin/certbot renew', $entries[3]['command']);
        $this->assertNull($entries[3]['resolvedPath']);
        $this->assertSame(4, $result['summary']['cronEntryCount']);
        $this->assertContains([
            'from' => 'script:deploy/app.crontab',
            'to' => 'script:scripts/backup.sh',
            'type' => 'schedules_script',
            'source' => $crontab['path'],
            'schedule' => '*/15 2-4 * * 1-5',
        ], $result['edges']);
    }

    private function deleteDirectory(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $current = $path . DIRECTORY_SEPARATOR . $item;
            if (is_link($current) || is_file($current)) {
                if (!unlink($current)) {
                    throw new RuntimeException("Cannot delete file: {$current}");
                }
                continue;
            }

            if (is_dir($current)) {
                $this->deleteDirectory($current);
                continue;
            }

            if (file_exists($current) && !unlink($current)) {
                throw new RuntimeException("Cannot delete file: {$current}");
            }
        }

        @rmdir($path);
    }
}
