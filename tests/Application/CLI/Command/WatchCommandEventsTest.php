<?php

namespace Tests\Application\CLI\Command;

use FlowEngine\Application\CLI\Command\WatchCommand;
use FlowEngine\Bootstrap\AnalysisWarningRegistry;
use FlowEngine\Console\ConsoleIO;
use PHPUnit\Framework\TestCase;

final class WatchCommandEventsTest extends TestCase
{
    protected function tearDown(): void
    {
        AnalysisWarningRegistry::reset();
        AnalysisWarningRegistry::disable();
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function emit(array $event): array
    {
        AnalysisWarningRegistry::enable();
        AnalysisWarningRegistry::record(['registry warning from the last analysis']);

        $io = new ConsoleIO();
        $io->useAnalysisWarnings(AnalysisWarningRegistry::all(...));

        ob_start();
        (new WatchCommand($io))->emitEvent($event);

        return json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_operational_events_do_not_inherit_registry_warnings(): void
    {
        $events = [
            ['event' => 'error', 'message' => 'boom'],
            ['event' => 'warning', 'reason' => 'directory_removed'],
            ['event' => 'watcher', 'mode' => 'auto', 'selected' => 'polling'],
            ['event' => 'retry', 'reason' => 'sources_changed', 'attempt' => 2],
        ];

        foreach ($events as $event) {
            self::assertSame($event, $this->emit($event), $event['event']);
        }
    }

    public function test_change_event_keeps_its_own_warnings_and_gets_the_registry_ones(): void
    {
        $payload = $this->emit(['event' => 'change', 'warnings' => ['own']]);

        self::assertSame(['own', 'registry warning from the last analysis'], $payload['warnings']);
    }
}
