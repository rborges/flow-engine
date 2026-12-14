<?php

declare(strict_types=1);

namespace Tests\Application\ProjectMap;

use FlowEngine\Application\Policy\DefaultNodeVisibilityPolicy;
use FlowEngine\Application\ProjectMap\LiteralFinder;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\FlowBuilder;
use PHPUnit\Framework\TestCase;

final class LiteralFinderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flow-engine-literal-' . uniqid('', true);
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function test_php_literals_outside_comments_with_containing_method(): void
    {
        $file = $this->write('RuleService.php', <<<'PHP'
<?php

namespace App;

/** Applies rule.approve when allowed. */
final class RuleService
{
    public function apply(): string
    {
        // rule.approve is the default
        /* 'rule.approve' */
        return 'rule.approve';
    }

    public function message(string $user): string
    {
        return "user {$user} hit Rule.Approve";
    }
}
PHP);
        $flow = $this->flow([
            new Node('App\\RuleService', 'apply', $file, 8, metadata: ['endLine' => 13]),
            new Node('App\\RuleService', 'message', $file, 15, metadata: ['endLine' => 18]),
        ]);

        $result = (new LiteralFinder())->find($flow, [$file], 'rule.approve', 10);

        $this->assertSame('literal_find', $result['kind']);
        $this->assertSame('literal', $result['type']);
        $this->assertFalse($result['truncated']);
        $this->assertSame(
            [[$file, 12, 'App\\RuleService::apply'], [$file, 17, 'App\\RuleService::message']],
            array_map(static fn(array $m): array => [$m['file'], $m['line'], $m['node']], $result['matches'])
        );
        $this->assertSame('rule.approve', $result['matches'][0]['literal']);
    }

    public function test_typescript_literals_skip_line_and_block_comments(): void
    {
        $file = $this->write('rules.ts', <<<'TS'
// 'order.created' is emitted below
/* "order.created" */
export function emit(bus: Bus): void {
  bus.publish('order.created');
}
const label = `event ${name} order.created`;
TS);
        $flow = $this->flow([
            new Node('rules', 'emit', $file, 3, 'typescript', ['endLine' => 5]),
        ]);

        $result = (new LiteralFinder())->find($flow, [$file], 'order.created', 10);

        $this->assertSame(
            [[4, 'typescript:rules::emit'], [6, null]],
            array_map(static fn(array $m): array => [$m['line'], $m['node']], $result['matches'])
        );
    }

    public function test_python_literals_skip_comments_and_docstrings(): void
    {
        $file = $this->write('rules.py', <<<'PY'
def check(event):
    """Handles payment.failed events."""
    # 'payment.failed' here is a comment
    return event == "payment.failed"
PY);
        $flow = $this->flow([new Node('', 'check', $file, 1, 'python', null, Node::TYPE_FUNCTION)]);

        $result = (new LiteralFinder())->find($flow, [$file], 'payment.failed', 10);

        $this->assertCount(1, $result['matches']);
        $this->assertSame(4, $result['matches'][0]['line']);
        $this->assertSame($flow->nodes()[0]->id(), $result['matches'][0]['node']);
    }

    public function test_limit_truncates_matches(): void
    {
        $file = $this->write('keys.php', "<?php\n\$a = 'key.one';\n\$b = 'key.two';\n\$c = 'key.three';\n");

        $result = (new LiteralFinder())->find($this->flow([]), [$file], 'key.', 2);

        $this->assertCount(2, $result['matches']);
        $this->assertTrue($result['truncated']);
        $this->assertSame([2, 3], array_column($result['matches'], 'line'));
    }

    public function test_query_shorter_than_minimum_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 3 characters');

        (new LiteralFinder())->find($this->flow([]), [], 'ab', 10);
    }

    public function test_unparseable_php_file_is_skipped(): void
    {
        $broken = $this->write('broken.php', "<?php\n\$a = 'needle.x'\nfunction (\n");
        $good = $this->write('good.php', "<?php\n\$a = 'needle.x';\n");

        $result = (new LiteralFinder())->find($this->flow([]), [$broken, $good], 'needle', 10);

        $this->assertSame([$good], array_column($result['matches'], 'file'));
    }

    public function test_non_utf8_literals_are_scrubbed_and_keep_the_payload_encodable(): void
    {
        $latin1 = $this->write('a_latin1.php', "<?php\n\$a = 'Configura\xE7\xE3o inv\xE1lida';\n");
        $scanned = $this->write('b_latin1.ts', "const a = 'Configura\xE7\xE3o inv\xE1lida';\n");
        $utf8 = $this->write('c_utf8.php', "<?php\n\$a = 'Configuração válida';\n");

        $result = (new LiteralFinder())->find($this->flow([]), [$latin1, $scanned, $utf8], 'Configura', 10);

        $json = json_encode($result, JSON_THROW_ON_ERROR);
        $this->assertIsString($json);
        $this->assertSame([$latin1, $scanned, $utf8], array_column($result['matches'], 'file'));
        $this->assertSame("Configura??o inv?lida", $result['matches'][0]['literal']);
        $this->assertSame("Configura??o inv?lida", $result['matches'][1]['literal']);
        $this->assertSame('Configuração válida', $result['matches'][2]['literal']);
    }

    public function test_long_non_utf8_literal_is_cut_on_characters_after_scrubbing(): void
    {
        $file = $this->write('long.php', "<?php\n\$a = 'needle " . str_repeat("\xE7\xE3", 100) . "';\n");

        $result = (new LiteralFinder())->find($this->flow([]), [$file], 'needle', 10);

        $literal = $result['matches'][0]['literal'];
        $this->assertTrue(mb_check_encoding($literal, 'UTF-8'));
        $this->assertSame(120, mb_strlen($literal, 'UTF-8'));
    }

    private function write(string $name, string $content): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    /** @param Node[] $nodes */
    private function flow(array $nodes): Flow
    {
        return (new FlowBuilder(new DefaultNodeVisibilityPolicy()))->build($nodes, []);
    }
}
