<?php

namespace Tests\Application\MCP;

use FlowEngine\Application\MCP\ResponseBudget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResponseBudgetTest extends TestCase
{
    private ResponseBudget $budget;

    protected function setUp(): void
    {
        $this->budget = new ResponseBudget();
    }

    public function test_payload_within_budget_is_returned_unchanged(): void
    {
        $text = json_encode(['a' => 1, 'b' => 'two']);

        $this->assertSame($text, $this->budget->apply($text, 512, null));
    }

    public function test_payload_exactly_at_the_limit_is_returned_unchanged(): void
    {
        $text = str_repeat('é', 600);

        $this->assertSame($text, $this->budget->apply($text, 600, null));

        $over = $this->decode($this->budget->apply($text . 'x', 600, null));
        $this->assertTrue($over['truncated']);
        $this->assertSame(601, $over['originalChars']);
    }

    public function test_max_chars_below_minimum_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_chars must be at least ' . ResponseBudget::MIN_MAX_CHARS);

        $this->budget->apply('x', ResponseBudget::MIN_MAX_CHARS - 1, null);
    }

    public function test_offset_beyond_the_payload_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('offset 11 is beyond the payload (originalChars: 10)');

        $this->budget->apply(str_repeat('a', 10), 512, 11);
    }

    public function test_json_digest_keeps_top_level_structure_and_counts_cut_arrays(): void
    {
        $items = [];
        for ($i = 0; $i < 500; $i++) {
            $items[] = ['id' => 'App\\Service\\Thing' . $i . '::run', 'callers' => $i];
        }
        $text = json_encode(['kind' => 'project_map', 'items' => $items, 'warnings' => []], JSON_PRETTY_PRINT);

        $out = $this->budget->apply($text, 2000, null);
        $envelope = $this->decode($out);

        $this->assertLessThanOrEqual(2000, mb_strlen($out, 'UTF-8'));
        $this->assertTrue($envelope['truncated']);
        $this->assertSame('json', $envelope['format']);
        $this->assertSame(2000, $envelope['maxChars']);
        $this->assertSame(mb_strlen($text, 'UTF-8'), $envelope['originalChars']);
        $digest = $envelope['digest'];
        $this->assertSame('project_map', $digest['kind']);
        $this->assertSame([], $digest['warnings']);
        $this->assertNotEmpty($digest['items']);
        $this->assertSame($items[0], $digest['items'][0]);
        $this->assertSame(500, count($digest['items']) + $digest['itemsOmitted']);
        $this->assertSame(
            ['max_chars' => 2000, 'offset' => 0, 'expect_hash' => $envelope['originalHash']],
            $envelope['continuation']['arguments']
        );
    }

    public function test_json_digest_marks_shortened_strings(): void
    {
        $long = str_repeat('ã', 5000);
        $text = json_encode(['kind' => 'x', 'body' => $long], JSON_UNESCAPED_UNICODE);

        $out = $this->budget->apply($text, 1000, null);
        $envelope = $this->decode($out);

        $this->assertLessThanOrEqual(1000, mb_strlen($out, 'UTF-8'));
        $body = $envelope['digest']['body'];
        $this->assertMatchesRegularExpression('/^ã+… \[\+\d+ chars\]$/u', $body);
        preg_match('/\[\+(\d+) chars\]$/', $body, $m);
        $kept = mb_strlen($body, 'UTF-8') - mb_strlen('… [+' . $m[1] . ' chars]', 'UTF-8');
        $this->assertSame(5000, $kept + (int) $m[1]);
        $this->assertSame(1, $envelope['omitted']['stringsShortened']);
    }

    public function test_markdown_digest_cuts_at_a_line_boundary_and_counts_what_was_omitted(): void
    {
        $text = "# Context\n\n";
        for ($i = 0; $i < 300; $i++) {
            $text .= "- `App\\Node{$i}::handle` calls `App\\Other{$i}::run`\n";
        }

        $out = $this->budget->apply($text, 1500, null);
        $envelope = $this->decode($out);

        $this->assertLessThanOrEqual(1500, mb_strlen($out, 'UTF-8'));
        $this->assertSame('markdown', $envelope['format']);
        $digest = $envelope['digest'];
        $this->assertStringStartsWith($digest['head'], $text);
        $this->assertStringEndsWith("\n", $digest['head']);
        $this->assertFalse($digest['lineCut']);
        $this->assertSame(302, $digest['linesShown'] + $digest['linesOmitted']);
        $this->assertSame(mb_strlen($text, 'UTF-8') - mb_strlen($digest['head'], 'UTF-8'), $digest['charsOmitted']);
    }

    public function test_text_digest_with_one_huge_line_cuts_the_line_and_says_so(): void
    {
        $text = str_repeat('日本語', 2000);

        $out = $this->budget->apply($text, 700, null);
        $envelope = $this->decode($out);

        $this->assertLessThanOrEqual(700, mb_strlen($out, 'UTF-8'));
        $this->assertSame('text', $envelope['format']);
        $this->assertTrue($envelope['digest']['lineCut']);
        $this->assertSame(0, $envelope['digest']['linesShown']);
        $this->assertStringStartsWith($envelope['digest']['head'], $text);
        $this->assertNotSame('', $envelope['digest']['head']);
    }

    public function test_mermaid_diagram_is_treated_as_text(): void
    {
        $text = "flowchart LR\n";
        for ($i = 0; $i < 200; $i++) {
            $text .= "  n{$i}[\"App\\\\Node{$i}::run\"] --> n" . ($i + 1) . "\n";
        }

        $out = $this->budget->apply($text, 800, null);
        $envelope = $this->decode($out);

        $this->assertLessThanOrEqual(800, mb_strlen($out, 'UTF-8'));
        $this->assertSame('text', $envelope['format']);
        $this->assertStringStartsWith("flowchart LR\n", $envelope['digest']['head']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function payloads(): iterable
    {
        $json = json_encode(['nodes' => array_map(static fn(int $i) => ['id' => "ñ\\N{$i}", 'q' => "\"x\"\n"], range(1, 400))], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $markdown = "# Título\n\n" . str_repeat("- linha com acento é ç 🙂 e `code`\n", 300);
        $text = str_repeat("plain\ttext with \"quotes\" and \\ backslashes and emoji 🚀\n", 200) . 'no trailing newline';

        yield 'json' => [$json, 512];
        yield 'markdown' => [$markdown, 600];
        yield 'text' => [$text, 1024];
        yield 'control characters' => [str_repeat("\x01\x02\x1f", 700), 512];
    }

    #[DataProvider('payloads')]
    public function test_continuation_walks_the_whole_payload_back_to_the_original(string $text, int $max): void
    {
        $first = $this->decode($this->budget->apply($text, $max, null));
        $arguments = $first['continuation']['arguments'];
        $rebuilt = '';
        $calls = 0;

        while ($arguments !== null) {
            $this->assertSame($max, $arguments['max_chars']);
            $out = $this->budget->apply($text, $max, $arguments['offset']);
            $this->assertLessThanOrEqual($max, mb_strlen($out, 'UTF-8'));
            $window = $this->decode($out);
            $this->assertSame($arguments['offset'], $window['offset']);
            $this->assertSame(mb_strlen($rebuilt, 'UTF-8'), $window['offset']);
            $this->assertSame($first['originalHash'], $window['originalHash']);
            $this->assertGreaterThan(0, mb_strlen($window['chunk'], 'UTF-8'));
            $rebuilt .= $window['chunk'];
            $arguments = $window['continuation']['arguments'] ?? null;
            $this->assertLessThan(10000, ++$calls);
        }

        $this->assertSame($text, $rebuilt);
    }

    public function test_window_of_a_payload_that_fits_says_it_is_complete(): void
    {
        $window = $this->decode($this->budget->apply('short', 512, 0));

        $this->assertFalse($window['truncated']);
        $this->assertSame('short', $window['chunk']);
        $this->assertNull($window['continuation']);
    }

    public function test_every_budget_from_the_minimum_up_is_honoured(): void
    {
        $text = json_encode(['a' => array_fill(0, 300, str_repeat('ü', 40)), 'b' => ['c' => ['d' => ['e' => range(1, 300)]]]], JSON_UNESCAPED_UNICODE);

        for ($max = ResponseBudget::MIN_MAX_CHARS; $max < 4000; $max += 97) {
            $out = $this->budget->apply($text, $max, null);
            $this->assertLessThanOrEqual($max, mb_strlen($out, 'UTF-8'), "max_chars {$max}");
            $this->assertTrue($this->decode($out)['truncated']);
        }
    }

    public function test_window_continuation_carries_the_hash_of_the_original(): void
    {
        $text = str_repeat('abcdef', 400);
        $first = $this->decode($this->budget->apply($text, 512, null));
        $arguments = $first['continuation']['arguments'];
        $this->assertSame($first['originalHash'], $arguments['expect_hash']);

        $window = $this->decode($this->budget->apply($text, 512, $arguments['offset'], $arguments['expect_hash']));

        $this->assertSame($first['originalHash'], $window['continuation']['arguments']['expect_hash']);
        $this->assertSame($window['offset'] + mb_strlen($window['chunk']), $window['continuation']['arguments']['offset']);
    }

    public function test_window_of_an_output_that_changed_is_an_explicit_error_within_the_budget(): void
    {
        $first = $this->decode($this->budget->apply(str_repeat('abcdef', 400), 512, null));
        $arguments = $first['continuation']['arguments'];
        $changed = str_repeat('abcdeg', 400);

        try {
            $this->budget->apply($changed, 512, $arguments['offset'], $arguments['expect_hash']);
            $this->fail('a window of a different output must not be returned');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('output changed since the first window', $e->getMessage());
            $this->assertStringContainsString('restart from offset 0', $e->getMessage());
            $this->assertLessThanOrEqual(512, mb_strlen($e->getMessage(), 'UTF-8'));
        }
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
