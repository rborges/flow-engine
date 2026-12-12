<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use FlowEngine\Infrastructure\Analyzer\TypeScriptParser;
use PHPUnit\Framework\TestCase;

/**
 * T45: declaração vista por prefixo que não vira nó aparece como diagnóstico, nunca em silêncio.
 */
final class ParseDiagnosticsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/parse-diagnostics-' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_python_reports_declarations_it_could_not_model_with_line_and_text(): void
    {
        $file = $this->write('m.py', <<<'PY'
def modeled():
    return 1

def generic[T](x: T) -> T:
    return x

class Split(
    Base,
):
    def method(self):
        return 1

async def also_modeled():
    return 2
PY);

        $result = (new PythonParser(new DefaultNodeFactory(), $this->dir))->parse($file);

        self::assertSame(
            [
                ['line' => 4, 'text' => 'def generic[T](x: T) -> T:'],
                ['line' => 7, 'text' => 'class Split('],
            ],
            $result['diagnostics'],
        );
    }

    public function test_python_does_not_flag_modeled_nested_prose_or_multiline_signatures(): void
    {
        $file = $this->write('ok.py', <<<'PY'
class Service(Base):
    """
    class instances are created lazily
    """
    def run(
        self,
        value,
    ):
        def nested():
            return 1
        return nested()

async def go(a, b):
    return a
PY);

        $result = (new PythonParser(new DefaultNodeFactory(), $this->dir))->parse($file);

        self::assertSame([], $result['diagnostics']);
    }

    public function test_python_ignores_declaration_lookalikes_inside_docstrings_and_triple_quoted_strings(): void
    {
        $file = $this->write('doc.py', <<<'PY'
def modeled():
    """
    Example of the settings holder:

    class Meta:
        pass

    def generic[T](x): ...
    """
    return 1

TEMPLATE = '''
class Meta:
    pass
'''
PY);

        $result = (new PythonParser(new DefaultNodeFactory(), $this->dir))->parse($file);

        self::assertSame([], $result['diagnostics']);
    }

    public function test_typescript_reports_export_default_class_and_other_unmodeled_declarations(): void
    {
        $file = $this->write('a.ts', <<<'TS'
export default class Foo {
  bar() { return 1; }
}
export class Modeled {
  run() { return 1; }
}
export function ok() {}
export default function () {}
function* gen() {}
TS);

        $result = (new TypeScriptParser(new DefaultNodeFactory(), $this->dir, 'typescript'))->parse($file);

        self::assertSame(
            [
                ['line' => 1, 'text' => 'export default class Foo {'],
                ['line' => 8, 'text' => 'export default function () {}'],
                ['line' => 9, 'text' => 'function* gen() {}'],
            ],
            $result['diagnostics'],
        );
    }

    public function test_typescript_ignores_nested_declarations_and_modeled_forms(): void
    {
        $file = $this->write('b.ts', <<<'TS'
export abstract class Base {
  run() {
    function inner() { return 1; }
    class Local {}
    return inner();
  }
}
export default function named() {}
async function top() {}
// function commented() {}
TS);

        $result = (new TypeScriptParser(new DefaultNodeFactory(), $this->dir, 'typescript'))->parse($file);

        self::assertSame([], $result['diagnostics']);
    }

    private function write(string $name, string $content): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }
}
