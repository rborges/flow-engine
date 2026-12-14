<?php

namespace Tests\Application\MCP;

use FlowEngine\Application\MCP\BudgetedTool;
use FlowEngine\Application\MCP\McpServer;
use FlowEngine\Application\MCP\McpTool;
use FlowEngine\Application\MCP\ResponseBudget;
use PHPUnit\Framework\TestCase;

/** max_chars through tools/call: every tool, every payload type, end to end. */
class McpResponseBudgetTest extends TestCase
{
    private McpServer $server;
    private string $project;

    protected function setUp(): void
    {
        $this->server = new McpServer();
        $this->project = sys_get_temp_dir() . '/flow-engine-budget-' . uniqid('', true);
        $this->writeProject($this->project);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->project);
    }

    public function test_every_tool_declares_max_chars_and_offset(): void
    {
        $response = $this->server->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        foreach ($response['result']['tools'] as $tool) {
            $properties = $tool['inputSchema']['properties'];
            $this->assertSame('integer', $properties['max_chars']['type'], $tool['name']);
            $this->assertSame('integer', $properties['offset']['type'], $tool['name']);
            $this->assertNotContains('max_chars', $tool['inputSchema']['required'] ?? [], $tool['name']);
        }
    }

    public function test_every_tool_honours_the_minimum_budget(): void
    {
        foreach ($this->callsForEveryTool() as $tool => $arguments) {
            $plain = $this->call($tool, $arguments);
            $budgeted = $this->call($tool, $arguments + ['max_chars' => ResponseBudget::MIN_MAX_CHARS]);

            $this->assertFalse($plain['isError'] ?? false, $tool . ': ' . $plain['content'][0]['text']);
            $text = $budgeted['content'][0]['text'];
            $this->assertLessThanOrEqual(ResponseBudget::MIN_MAX_CHARS, mb_strlen($text, 'UTF-8'), $tool);
            $original = $plain['content'][0]['text'];
            if (mb_strlen($original, 'UTF-8') <= ResponseBudget::MIN_MAX_CHARS) {
                $this->assertSame($original, $text, $tool);
                continue;
            }
            $envelope = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue($envelope['truncated'], $tool);
            $this->assertSame(mb_strlen($original, 'UTF-8'), $envelope['originalChars'], $tool);
        }
    }

    public function test_absent_max_chars_keeps_the_payload_byte_identical(): void
    {
        $arguments = ['project' => $this->project, 'mode' => 'full'];
        $first = $this->call('flow_map', $arguments)['content'][0]['text'];

        $this->assertSame($first, $this->call('flow_map', $arguments)['content'][0]['text']);
        $this->assertSame($first, $this->call('flow_map', $arguments + ['max_chars' => 10_000_000])['content'][0]['text']);
        $this->assertArrayNotHasKey('truncated', json_decode($first, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_json_payload_walks_back_to_the_original(): void
    {
        $this->assertWalksBack('flow_map', ['project' => $this->project, 'mode' => 'full'], 'json');
    }

    public function test_markdown_payload_walks_back_to_the_original(): void
    {
        $this->assertWalksBack('flow_context', ['project' => $this->project], 'markdown');
    }

    public function test_diagram_payload_walks_back_to_the_original(): void
    {
        $this->assertWalksBack('flow_lookup', [
            'project' => $this->project,
            'targetType' => 'entrypoint',
            'target' => 'App\\Http\\Controller0::handle',
            'format' => 'diagram',
            'depth' => 3,
        ], null);
    }

    public function test_budget_below_minimum_is_a_clear_error(): void
    {
        $response = $this->call('flow_map', ['project' => $this->project, 'max_chars' => 100]);

        $this->assertTrue($response['isError']);
        $this->assertSame('max_chars must be at least ' . ResponseBudget::MIN_MAX_CHARS . '.', $response['content'][0]['text']);
    }

    public function test_offset_without_max_chars_is_a_clear_error(): void
    {
        $response = $this->call('flow_map', ['project' => $this->project, 'offset' => 0]);

        $this->assertTrue($response['isError']);
        $this->assertSame('offset requires max_chars.', $response['content'][0]['text']);
    }

    public function test_error_message_also_honours_the_budget(): void
    {
        $missing = $this->project . '/' . str_repeat('missing-directory-', 60);
        $response = $this->call('flow_map', ['project' => $missing, 'max_chars' => ResponseBudget::MIN_MAX_CHARS]);

        $this->assertTrue($response['isError']);
        $this->assertLessThanOrEqual(ResponseBudget::MIN_MAX_CHARS, mb_strlen($response['content'][0]['text'], 'UTF-8'));
        $this->assertStringContainsString('error message truncated', $response['content'][0]['text']);
    }

    public function test_ambiguous_target_error_stays_json_within_the_budget(): void
    {
        $arguments = ['project' => $this->project, 'node' => 'cancel'];
        $plain = $this->call('flow_impact', $arguments)['content'][0]['text'];
        $full = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(ResponseBudget::MIN_MAX_CHARS, mb_strlen($plain, 'UTF-8'), 'fixture too small');

        $response = $this->call('flow_impact', $arguments + ['max_chars' => ResponseBudget::MIN_MAX_CHARS]);

        $this->assertTrue($response['isError']);
        $text = $response['content'][0]['text'];
        $this->assertLessThanOrEqual(ResponseBudget::MIN_MAX_CHARS, mb_strlen($text, 'UTF-8'));
        $error = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('node_target_unresolved', $error['kind']);
        $this->assertSame($full['ambiguousTotal'], $error['ambiguousTotal']);
        $this->assertGreaterThan(0, $error['ambiguousOmitted']);
        $this->assertSame(count($full['ambiguous']), count($error['ambiguous']) + $error['ambiguousOmitted']);
        $this->assertSame(array_slice($full['ambiguous'], 0, count($error['ambiguous'])), $error['ambiguous']);
    }

    public function test_large_json_error_is_cut_by_list_items_and_strings_not_by_characters(): void
    {
        $payload = [
            'kind' => 'node_target_unresolved',
            'query' => str_repeat('q', 900),
            'didYouMean' => array_map(static fn(int $i): string => "App\\Service\\Candidate{$i}::handle", range(1, 200)),
            'hint' => 'No node matches this target.',
        ];
        $tool = (new BudgetedTool())->decorate(new McpTool(
            name: 'boom',
            description: 'throws a large JSON error',
            inputSchema: ['type' => 'object', 'properties' => []],
            handler: static fn(array $args): string => throw new \InvalidArgumentException(
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            ),
        ));

        try {
            ($tool->handler)(['max_chars' => ResponseBudget::MIN_MAX_CHARS]);
            $this->fail('the handler error must propagate');
        } catch (\Throwable $e) {
            $message = $e->getMessage();
        }

        $this->assertLessThanOrEqual(ResponseBudget::MIN_MAX_CHARS, mb_strlen($message, 'UTF-8'));
        $error = json_decode($message, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('node_target_unresolved', $error['kind']);
        $this->assertSame('No node matches this target.', $error['hint']);
        $this->assertSame(200, count($error['didYouMean']) + $error['didYouMeanOmitted']);
        $this->assertLessThan(900, mb_strlen($error['query'], 'UTF-8'));
    }

    public function test_window_with_a_stale_expect_hash_is_an_error(): void
    {
        $arguments = ['project' => $this->project, 'mode' => 'full', 'max_chars' => ResponseBudget::MIN_MAX_CHARS];

        $response = $this->call('flow_map', $arguments + ['offset' => 0, 'expect_hash' => '0000000000000000']);

        $this->assertTrue($response['isError']);
        $this->assertStringContainsString('output changed since the first window', $response['content'][0]['text']);
    }

    public function test_expect_hash_without_max_chars_is_a_clear_error(): void
    {
        $response = $this->call('flow_map', ['project' => $this->project, 'expect_hash' => 'abc']);

        $this->assertTrue($response['isError']);
        $this->assertSame('expect_hash requires max_chars and offset.', $response['content'][0]['text']);
    }

    public function test_map_and_diagram_are_stable_across_calls_over_the_same_analysis(): void
    {
        $map = ['project' => $this->project, 'mode' => 'full'];
        $diagram = [
            'project' => $this->project,
            'targetType' => 'entrypoint',
            'target' => 'App\\Http\\Controller0::handle',
            'format' => 'diagram',
            'depth' => 3,
        ];
        $firstMap = $this->call('flow_map', $map)['content'][0]['text'];
        $firstDiagram = $this->call('flow_lookup', $diagram)['content'][0]['text'];

        sleep(1); // the timestamps in both outputs have second precision

        $this->assertSame($firstMap, $this->call('flow_map', $map)['content'][0]['text']);
        $this->assertSame($firstDiagram, $this->call('flow_lookup', $diagram)['content'][0]['text']);
    }

    /** @param array<string, mixed> $arguments */
    private function assertWalksBack(string $tool, array $arguments, ?string $format): void
    {
        $original = $this->call($tool, $arguments)['content'][0]['text'];
        $max = ResponseBudget::MIN_MAX_CHARS;
        $this->assertGreaterThan($max * 2, mb_strlen($original, 'UTF-8'), 'fixture too small to exercise the budget');

        $digest = json_decode($this->call($tool, $arguments + ['max_chars' => $max])['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        if ($format !== null) {
            $this->assertSame($format, $digest['format']);
        }
        $next = $digest['continuation']['arguments'];
        $rebuilt = '';
        while ($next !== null) {
            $text = $this->call($tool, $arguments + $next)['content'][0]['text'];
            $this->assertLessThanOrEqual($max, mb_strlen($text, 'UTF-8'));
            $window = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($digest['originalHash'], $window['originalHash']);
            $rebuilt .= $window['chunk'];
            $next = $window['continuation']['arguments'] ?? null;
        }

        $this->assertSame($original, $rebuilt);
    }

    /** @return array<string, array<string, mixed>> */
    private function callsForEveryTool(): array
    {
        $node = 'App\\Http\\Controller0::handle';

        return [
            'flow_map' => ['project' => $this->project, 'mode' => 'full'],
            'flow_infra_map' => ['project' => $this->project, 'mode' => 'full'],
            'flow_lookup' => ['project' => $this->project, 'targetType' => 'entrypoint', 'target' => $node, 'depth' => 3],
            'flow_find' => ['project' => $this->project, 'query' => 'Service', 'limit' => 50],
            'flow_context' => ['project' => $this->project],
            'flow_impact' => ['project' => $this->project, 'node' => $node],
            'flow_risk' => ['project' => $this->project, 'node' => $node],
            'flow_refactor_plan' => ['project' => $this->project, 'node' => $node],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(string $tool, array $arguments): array
    {
        $response = $this->server->dispatch([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);

        return $response['result'];
    }

    private function writeProject(string $project): void
    {
        $this->writeFile($project . '/flow-engine.json', '{"version":"1.0","context":{"type":"php"},"scan":{"include":["src"],"extensions":["php"]}}');
        for ($i = 0; $i < 12; $i++) {
            $this->writeFile($project . "/src/Http/Controller{$i}.php", <<<PHP
<?php

namespace App\Http;

use App\Service\OrderService{$i};

final class Controller{$i}
{
    public function __construct(private OrderService{$i} \$service) {}

    public function handle(): void
    {
        \$this->service->place();
        \$this->service->cancel();
    }
}
PHP);
            $next = ($i + 1) % 12;
            $this->writeFile($project . "/src/Service/OrderService{$i}.php", <<<PHP
<?php

namespace App\Service;

final class OrderService{$i}
{
    public function __construct(private OrderService{$next} \$next) {}

    public function place(): void
    {
        \$this->validate();
        \$this->next->cancel();
    }

    public function cancel(): void
    {
        \$this->validate();
    }

    private function validate(): void {}
}
PHP);
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
