<?php

namespace Tests\Application\CLI\Command;

use FlowEngine\Application\CLI\Command\BugsCommand;
use FlowEngine\Console\ConsoleIO;
use PHPUnit\Framework\TestCase;

final class BugsCommandTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/flow-engine-bugs-command-' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
        file_put_contents($this->tmpDir . '/flow-engine.json', (string) json_encode([
            'version' => '1.0',
            'context' => ['type' => 'python', 'autoload' => null],
            'scan' => ['include' => ['.'], 'exclude' => [], 'extensions' => ['py']],
        ]));
        file_put_contents($this->tmpDir . '/app.py', "def run(items=[]):\n    return len(items)\n");
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->tmpDir);
    }

    public function test_prints_json_by_default(): void
    {
        $report = json_decode($this->runCommand(['bin/engine.php', 'bugs', $this->tmpDir]), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $report['totalBugs']);
        self::assertSame(['python_mutable_default_arg'], array_column($report['bugs'], 'type'));
    }

    public function test_format_text_keeps_the_text_report(): void
    {
        $output = $this->runCommand(['bin/engine.php', 'bugs', $this->tmpDir, '--format=text']);

        self::assertStringStartsWith("Bug Detection Report\n", $output);
    }

    /** @param string[] $argv */
    private function runCommand(array $argv): string
    {
        ob_start();
        (new BugsCommand($this->createStub(ConsoleIO::class)))->handle($argv);

        return (string) ob_get_clean();
    }
}
