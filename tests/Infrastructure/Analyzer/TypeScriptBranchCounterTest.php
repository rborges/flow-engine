<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\TypeScriptBranchCounter;
use FlowEngine\Infrastructure\Analyzer\TypeScriptParser;
use PHPUnit\Framework\TestCase;

final class TypeScriptBranchCounterTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/ts-branch-test-' . uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->tempDir);
    }

    /** @return array<string, Node> method => node */
    private function nodes(string $name, string $content, string $language = 'typescript'): array
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, $content);
        $result = (new TypeScriptParser(new DefaultNodeFactory(), $this->tempDir, $language))->parse($path);

        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        return $nodes;
    }

    public function test_counts_decision_points_of_functions_methods_and_arrow_functions(): void
    {
        $nodes = $this->nodes('service.ts', <<<'TS'
export function classify(n: number, label?: string): string {
    if (n < 0 && label) {
        return 'negative';
    } else if (n === 0 || n === 1) {
        return 'small';
    } else {
        for (const x of [1, 2]) { log(x); }
        for (let i = 0; i < n; i++) {}
        while (n > 10) { n--; }
        do { n++; } while (n < 5);
    }
    return label ?? 'other';
}

export class Router {
    route(kind: string, user?: User): number {
        switch (kind) {
            case 'a':
                return 1;
            case 'b':
                return user?.id ?? 2;
            default:
                return 0;
        }
    }

    async save(item: Item): Promise<{ ok: boolean }> {
        try {
            await this.repo.put(item);
        } catch (e) {
            return { ok: item.retry ? true : false };
        }
        return { ok: true };
    }

    handle = async (e: Event): Promise<void> => {
        if (e.defaultPrevented) {
            return;
        }
    };
}

export const pick = (a?: number, b?: number) => (a ? a : b);

const plain = () => {
    return 1;
};
TS);
        $counter = new TypeScriptBranchCounter();

        // if, &&, else if, ||, for-of, for, while, do-while, ?? ; `label?:` is an optional parameter
        self::assertSame(10, $counter->complexityOf($nodes['classify']));
        // two `case` (not `default`), `??`; `?.` and `user?:` are not branches
        self::assertSame(4, $counter->complexityOf($nodes['route']));
        // catch and ternary; the `{ ok: boolean }` return type is not the body
        self::assertSame(3, $counter->complexityOf($nodes['save']));
        self::assertSame(2, $counter->complexityOf($nodes['handle']));
        // expression-bodied arrow: ternary; optional parameters are not branches
        self::assertSame(2, $counter->complexityOf($nodes['pick']));
        self::assertSame(1, $counter->complexityOf($nodes['plain']));
    }

    public function test_strings_template_text_regex_and_comments_are_not_code(): void
    {
        $nodes = $this->nodes('text.ts', <<<'TS'
export function quiet(s: string): string {
    // if (a && b) { for (;;) {} }
    /* while (x || y) ? a : b */
    const msg = 'if (a && b) ? c : d';
    const other = "case x: while (y || z)";
    const re = /if|for|\?\?|&&/g;
    const tpl = `for ${s ? 'a' : 'b'} while (a && b) ?? c`;
    return msg + other + re.source + tpl;
}
TS);

        // only the ternary inside the template expression `${...}` is code
        self::assertSame(2, (new TypeScriptBranchCounter())->complexityOf($nodes['quiet']));
    }

    public function test_body_is_scoped_to_the_node_and_object_keys_are_not_keywords(): void
    {
        $nodes = $this->nodes('scope.ts', <<<'TS'
export function first(a: boolean): number {
    const opts = { if: 1, case: 2, catch: 3 };
    return a ? opts.if : opts.case;
}

export function second(a: boolean, b: boolean): boolean {
    return a && b;
}
TS);
        $counter = new TypeScriptBranchCounter();

        self::assertSame(2, $counter->complexityOf($nodes['first']));
        self::assertSame(2, $counter->complexityOf($nodes['second']));
    }

    public function test_tsx_jsx_text_is_not_code_and_jsx_expressions_are(): void
    {
        $nodes = $this->nodes('Card.tsx', <<<'TSX'
export function Card({ user, admin }: Props) {
    return (
        <div className="card">
            <p>Click if you want, or wait && see?</p>
            {admin && <Badge />}
            {user ? <span>{user.name}</span> : null}
        </div>
    );
}
TSX);

        self::assertSame(3, (new TypeScriptBranchCounter())->complexityOf($nodes['Card']));
    }

    public function test_javascript_counter_reads_js_files(): void
    {
        $nodes = $this->nodes('util.js', <<<'JS'
export function parse(input) {
    if (!input) {
        return null;
    }
    return input.items.map((i) => (i.ok || i.forced ? i : null));
}
JS, 'javascript');
        $counter = new TypeScriptBranchCounter('javascript');

        self::assertSame('javascript', $counter->language());
        self::assertSame(4, $counter->complexityOf($nodes['parse']));
    }

    public function test_not_computed_when_the_body_cannot_be_located(): void
    {
        $path = $this->tempDir . '/f.ts';
        file_put_contents($path, "export function f(a) {\n    return a ? 1 : 2;\n}\n");
        $counter = new TypeScriptBranchCounter();

        self::assertSame(2, $counter->complexityOf(new Node('f', 'f', $path, 1, 'typescript', ['endLine' => 3])));
        self::assertNull($counter->complexityOf(new Node('f', 'f', $path, 1, 'typescript')), 'no endLine');
        self::assertNull($counter->complexityOf(new Node('f', 'f', $path . '.missing', 1, 'typescript', ['endLine' => 3])));
        self::assertSame('typescript', $counter->language());
    }
}
