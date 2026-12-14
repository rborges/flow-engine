<?php

namespace Tests\Application\CLI\Command;

use FlowEngine\Application\CLI\Command\InteractiveCommand;
use FlowEngine\Bootstrap\AnalysisWarningRegistry;
use FlowEngine\Console\ConsoleIO;
use FlowEngine\Infrastructure\Config\BundledLibraryDetector;
use PHPUnit\Framework\TestCase;

final class InteractiveCommandWarningsTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/flow-engine-interactive-' . uniqid('', true);
        mkdir($this->project, 0777, true);
        file_put_contents($this->project . '/flow-engine.json', (string) json_encode([
            'version' => '1.0',
            'context' => ['type' => 'python'],
            'scan' => ['include' => ['.'], 'extensions' => ['py']],
        ]));
        file_put_contents($this->project . '/a.py', "def f():\n    return 1\n");
    }

    protected function tearDown(): void
    {
        AnalysisWarningRegistry::reset();
        AnalysisWarningRegistry::disable();
        exec('rm -rf ' . escapeshellarg($this->project));
    }

    public function test_each_analysis_of_the_session_starts_without_the_warnings_of_the_previous_one(): void
    {
        AnalysisWarningRegistry::enable();
        AnalysisWarningRegistry::record(['warning left by an earlier analysis of the session']);

        $io = new ConsoleIO();
        $io->useAnalysisWarnings(AnalysisWarningRegistry::all(...));
        $command = new InteractiveCommand($io, new BundledLibraryDetector());

        // runAnalysis is what each menu choice calls; the menu itself reads STDIN.
        $run = new \ReflectionMethod($command, 'runAnalysis');
        ob_start();
        $run->invoke($command, $this->project, 'metrics');
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('warning left by an earlier analysis', $output);
        self::assertNotSame([], json_decode($output, true, 512, JSON_THROW_ON_ERROR));
    }
}
