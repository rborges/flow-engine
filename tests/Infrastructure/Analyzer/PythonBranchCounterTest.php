<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\PythonBranchCounter;
use PHPUnit\Framework\TestCase;

final class PythonBranchCounterTest extends TestCase
{
    private function complexity(string $source, string $needle = 'def '): ?int
    {
        $lines = preg_split('/\R/', $source);
        foreach ($lines as $idx => $line) {
            if (str_contains($line, $needle)) {
                return (new PythonBranchCounter())->complexityFromLines($lines, $idx);
            }
        }

        self::fail('header not found');
    }

    public function test_function_without_branches_is_one(): void
    {
        self::assertSame(1, $this->complexity("def f(a):\n    return a\n"));
    }

    public function test_counts_if_elif_for_while_except_and_or(): void
    {
        $source = <<<'PY'
def f(items):
    for i in items:
        if i and i > 1:
            pass
        elif i or i < 0:
            pass
    while items:
        items.pop()
    try:
        pass
    except ValueError:
        pass
PY;

        // for + if + and + elif + or + while + except
        self::assertSame(8, $this->complexity($source));
    }

    public function test_counts_ternary_and_comprehension_filter_but_not_comprehension_for(): void
    {
        $source = <<<'PY'
def f(xs):
    a = [x for x in xs if x]
    b = 1 if a else 2
    return a, b
PY;

        self::assertSame(3, $this->complexity($source));
    }

    public function test_ignores_strings_docstrings_and_comments(): void
    {
        $source = <<<'PY'
def f(a):
    """
    if a and b or c:
    for while except
    """
    # if for while
    s = "if a and b"
    t = 'for x in y'  # or
    u = """multi
if line
"""
    return a
PY;

        self::assertSame(1, $this->complexity($source));
    }

    public function test_body_ends_at_the_next_line_with_header_indentation(): void
    {
        $source = <<<'PY'
def first(a):
    if a:
        return 1
    return 0


def second(a):
    if a:
        if a > 1:
            return 2
    return 3
PY;

        self::assertSame(2, $this->complexity($source, 'def first'));
        self::assertSame(3, $this->complexity($source, 'def second'));
    }

    public function test_method_inside_class_stops_at_sibling_method(): void
    {
        $source = <<<'PY'
class C:
    def a(self, x):
        if x:
            return 1
        return 0

    def b(self, x):
        for i in x:
            pass
PY;

        self::assertSame(2, $this->complexity($source, 'def a'));
        self::assertSame(2, $this->complexity($source, 'def b'));
    }

    public function test_multiline_signature_defaults_are_not_body(): void
    {
        $source = <<<'PY'
def f(
    a,
    b=(1 if True else 2),
) -> dict[str, int]:
    return {"a": a}
PY;

        self::assertSame(1, $this->complexity($source));
    }

    public function test_one_liner_body_shares_the_header_line(): void
    {
        self::assertSame(2, $this->complexity("def f(a): return a if a else 0\n"));
    }

    public function test_non_def_line_is_not_computed(): void
    {
        $lines = ["x = 1 if y else 2"];

        self::assertNull((new PythonBranchCounter())->complexityFromLines($lines, 0));
    }

    public function test_complexity_of_reads_the_node_file_and_line(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pybranch');
        file_put_contents($file, "import os\n\n\ndef f(a):\n    if a:\n        return 1\n    return 0\n");

        try {
            $node = new Node('mod', 'f', $file, 4, 'python');
            self::assertSame(2, (new PythonBranchCounter())->complexityOf($node));

            self::assertNull((new PythonBranchCounter())->complexityOf(new Node('mod', 'f', $file, 1, 'python')));
            self::assertNull((new PythonBranchCounter())->complexityOf(new Node('mod', 'f', $file . '.missing', 4, 'python')));
        } finally {
            unlink($file);
        }
    }
}
