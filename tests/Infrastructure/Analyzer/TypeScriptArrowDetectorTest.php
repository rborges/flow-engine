<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Infrastructure\Analyzer\TypeScriptArrowDetector;
use FlowEngine\Infrastructure\Analyzer\TypeScriptLexicalScanner;
use PHPUnit\Framework\TestCase;

final class TypeScriptArrowDetectorTest extends TestCase
{
    /**
     * @param string[] $lines
     * @return array<int, int>
     */
    private function starts(array $lines, bool $jsx = false): array
    {
        return (new TypeScriptArrowDetector(new TypeScriptLexicalScanner($jsx)))->declarationStarts($lines);
    }

    public function test_declarations_whose_value_is_an_arrow_function_map_to_the_arrow_line(): void
    {
        self::assertSame([1 => 1, 2 => 4, 6 => 6, 7 => 7], $this->starts([
            'export const one = (a: number) => a;',
            'const two = async (',
            '    b: string,',
            '): Promise<void> => {',
            '};',
            'private handler = <T>(value: T): T => value;',
            'let three = () => {',
            '};',
        ]));
    }

    public function test_parenthesized_values_that_are_not_arrows_are_rejected(): void
    {
        self::assertSame([], $this->starts([
            'const sum = (a + b);',
            'const list = (items).map((x) => x);',
            'const wrapped = (',
            '    run(() => 1)',
            ');',
        ]));
    }

    public function test_tsx_generic_arrow_needs_the_disambiguating_comma_or_extends(): void
    {
        self::assertSame([1 => 1, 2 => 2], $this->starts([
            'const a = <T,>(x: T) => x;',
            'const b = <T extends object>(x: T) => x;',
            'const c = <T>(x: T) => x;',
        ], true));
    }
}
