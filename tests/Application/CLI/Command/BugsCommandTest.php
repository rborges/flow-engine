<?php

namespace Tests\Application\CLI\Command;

use FlowEngine\Application\CLI\Command\BugsCommand;
use FlowEngine\Console\ConsoleIO;
use PHPUnit\Framework\TestCase;

/** JSON as the default output is covered in Tests\Integration\HonestReportsTest. */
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

    public function test_format_text_keeps_the_text_report(): void
    {
        ob_start();
        try {
            (new BugsCommand($this->createStub(ConsoleIO::class)))
                ->handle(['bin/engine.php', 'bugs', $this->tmpDir, '--format=text']);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertStringStartsWith("Bug Detection Report\n", $output);
        self::assertStringContainsString('python_mutable_default_arg', $output);
    }
}
