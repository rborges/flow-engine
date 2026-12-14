<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Infrastructure\Analyzer\TypeScriptJsxEdgeMask;
use FlowEngine\Infrastructure\Analyzer\TypeScriptLexicalScanner;
use PHPUnit\Framework\TestCase;

final class TypeScriptLexicalScannerTest extends TestCase
{
    /**
     * @param string[] $lines
     * @return string[]
     */
    private function scan(array $lines, bool $jsx = false): array
    {
        $scanner = new TypeScriptLexicalScanner($jsx);
        $state = $scanner->newState();

        $code = [];
        foreach ($lines as $line) {
            $code[] = $scanner->structuralCode($line, $state);
        }

        return $code;
    }

    public function test_strings_comments_and_regex_literals_are_blanked_keeping_offsets(): void
    {
        $code = $this->scan([
            'const a = "x{"; // }',
            "const r = /[}]/g; /* { */ go('}');",
        ]);

        self::assertSame('const a =     ;     ', $code[0]);
        self::assertSame('const r =      g;         go(   );', $code[1]);
    }

    public function test_block_comment_spans_lines(): void
    {
        $code = $this->scan(['a(); /* {', '} */ b();']);

        self::assertSame('a();     ', $code[0]);
        self::assertSame('     b();', $code[1]);
    }

    public function test_template_text_is_blanked_and_its_expressions_kept(): void
    {
        $scanner = new TypeScriptLexicalScanner(false);
        $state = $scanner->newState();

        $code = $scanner->structuralCode('const s = `a{ ${b(c)} }`;', $state);

        self::assertSame('const s =       b(c)    ;', $code);
        self::assertSame('` ' . $code, TypeScriptLexicalScanner::withTemplateMarker($code, $state));
    }

    public function test_generic_parameter_lists_are_recorded_and_brace_bodies_counted(): void
    {
        $scanner = new TypeScriptLexicalScanner(false);
        $state = $scanner->newState();

        $scanner->structuralCode('function f<T>(x: T) {', $state);

        self::assertSame([10], $state['genericOffsets']);
        self::assertTrue($state['lastOpenedBraceIsBody']);
        self::assertSame(1, $state['openedBodyCount']);
    }

    public function test_next_structural_line_skips_comment_lines_without_moving_the_state(): void
    {
        $scanner = new TypeScriptLexicalScanner(false);
        $state = $scanner->newState();
        $lines = ['// note', '/* x */', '  (args)'];

        self::assertSame('(args)', $scanner->nextStructuralLine($lines, 0, $state));
        self::assertSame($scanner->newState(), $state);
    }

    public function test_jsx_text_stays_in_the_structural_code_and_is_blanked_in_the_edge_mask(): void
    {
        $scanner = new TypeScriptLexicalScanner(true);
        $state = $scanner->newState();
        $mask = new TypeScriptJsxEdgeMask(true);

        $structural = $scanner->structuralCode('return <div title="a{">hello(world) {go()}</div>;', $state);
        $edge = $mask->mask($structural, $state['genericOffsets']);

        self::assertSame('return <div title=    >hello(world) {go()}</div>;', $structural);
        self::assertSame('return                              {go()}      ;', $edge);
    }

    public function test_edge_mask_is_the_identity_without_jsx_syntax(): void
    {
        $mask = new TypeScriptJsxEdgeMask(false);

        self::assertSame('a < b && <div>', $mask->mask('a < b && <div>'));
    }
}
