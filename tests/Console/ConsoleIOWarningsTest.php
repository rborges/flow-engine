<?php

namespace Tests\Console;

use FlowEngine\Console\ConsoleIO;
use PHPUnit\Framework\TestCase;

final class ConsoleIOWarningsTest extends TestCase
{
    public function test_json_gets_the_warnings_field_merged_without_duplicates(): void
    {
        $io = new ConsoleIO();
        $io->useAnalysisWarnings(static fn(): array => ['shared', 'from analysis']);

        ob_start();
        $io->json(['nodes' => [], 'warnings' => ['shared', 'own']]);
        $payload = json_decode((string) ob_get_clean(), true);

        $this->assertSame(['shared', 'own', 'from analysis'], $payload['warnings']);
    }

    public function test_json_without_pending_warnings_is_untouched(): void
    {
        $io = new ConsoleIO();
        $io->useAnalysisWarnings(static fn(): array => []);

        ob_start();
        $io->json(['nodes' => []]);
        $payload = json_decode((string) ob_get_clean(), true);

        $this->assertSame(['nodes' => []], $payload);
    }

    public function test_a_list_payload_cannot_hold_the_field_so_the_warning_is_not_marked_delivered(): void
    {
        $io = new ConsoleIO();
        $io->useAnalysisWarnings(static fn(): array => ['w']);

        ob_start();
        $io->json([1, 2]);
        $payload = json_decode((string) ob_get_clean(), true);

        $this->assertSame([1, 2], $payload);

        // Não foi entregue no JSON: o flush ainda a mandaria para stderr (coberto no teste de CLI).
        $reflection = new \ReflectionProperty($io, 'deliveredInJson');
        $this->assertSame([], $reflection->getValue($io));
    }
}
