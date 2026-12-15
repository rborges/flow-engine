<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A class header whose bases span lines is the same declaration as the one-line form. */
final class PythonParserMultilineClassTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/python-multiline-class-' . uniqid();
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/main.py');
        @rmdir($this->root);
    }

    /** @return array<string, array{string}> */
    public static function headers(): array
    {
        return [
            'one line' => ["class Repo(Base, Generic[int]):"],
            'closing parenthesis at column 0' => ["class Repo(\n    Base,\n    Generic[int],\n):"],
            'closing parenthesis on the last base' => ["class Repo(Base,\n           Generic[int]):"],
            'bases at column 0' => ["class Repo(\nBase\n):"],
            'comment with parenthesis' => ["class Repo(  # bases (two)\n    Base,  # first)\n\n    Generic[int],\n):"],
            'call in a keyword' => ["class Repo(\n    Base,\n    metaclass=make(\"x:(\"),\n):"],
            'call in a keyword, one line' => ["class Repo(Base, metaclass=make()):"],
        ];
    }

    #[DataProvider('headers')]
    public function test_methods_edges_and_inherited_calls_are_found(string $header): void
    {
        $result = $this->parse("class Base:\n    def ping(self):\n        return 1\n\n" . $header . <<<'PY'

    def load(self):
        return self.ping()

    def run(self):
        return self.load()

def build():
    return Repo().run()
PY);

        self::assertSame([], $result['diagnostics'] ?? []);
        self::assertSame(
            ['python:main.Base::ping', 'python:main.Repo::load', 'python:main.Repo::run', 'python:main::build', 'python:main.Base::__class', 'python:main.Repo::__class'],
            array_map(static fn($node): string => $node->id(), $result['nodes'])
        );
        $edges = array_map(static fn($edge): string => $edge->from() . ' > ' . $edge->to(), $result['edges']);
        self::assertContains('python:main.Repo::load > python:main.Base::ping', $edges);
        self::assertContains('python:main.Repo::run > python:main.Repo::load', $edges);
    }

    public function test_body_on_the_header_line_does_not_swallow_the_next_declaration(): void
    {
        $result = $this->parse("class Failure(\n    Exception\n): pass\n\ndef work():\n    return 1\n");

        self::assertSame(
            ['python:main::work', 'python:main.Failure::__class'],
            array_map(static fn($node): string => $node->id(), $result['nodes'])
        );
    }

    public function test_a_nested_multiline_class_is_ignored_and_the_outer_class_goes_on(): void
    {
        $result = $this->parse(<<<'PY'
class Outer:
    class Meta(
        object
    ):
        def hidden(self):
            return 1

    def visible(self):
        return 2
PY);

        self::assertSame(
            ['python:main.Outer::visible', 'python:main.Outer::__class'],
            array_map(static fn($node): string => $node->id(), $result['nodes'])
        );
    }

    public function test_calls_of_a_multiline_class_local_to_a_function_are_not_calls_of_the_function(): void
    {
        $result = $this->parse(<<<'PY'
def helper():
    return 1

def outer():
    class Local(
        object
    ):
        def run(self):
            return helper()
    return Local
PY);

        self::assertNotContains(
            'python:main::outer > python:main::helper',
            array_map(static fn($edge): string => $edge->from() . ' > ' . $edge->to(), $result['edges'])
        );
    }

    public function test_an_unclosed_header_stays_a_diagnostic(): void
    {
        $result = $this->parse("class Broken(\n    Base\n");

        self::assertCount(1, $result['diagnostics'] ?? []);
    }

    /** @return array<string, mixed> */
    private function parse(string $code): array
    {
        $file = $this->root . '/main.py';
        file_put_contents($file, $code);

        return (new PythonParser(new DefaultNodeFactory(), $this->root))->parse($file);
    }
}
