<?php

declare(strict_types=1);

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Infrastructure\Analyzer\TypeScriptTypeScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TypeScriptTypeScannerTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function annotations(): array
    {
        return [
            'class'                     => [' UserService, next: X', 'UserService'],
            'nullable class'            => [' UserService | null = null;', 'UserService'],
            'undefined and null'        => [' Foo | undefined | null)', 'Foo'],
            'qualified name'            => [' ns.Foo;', 'ns.Foo'],
            'generic keeps the base'    => [' Repository<User, Id>;', 'Repository'],
            'array of class'            => [' Foo[];', 'Array'],
            'primitive'                 => [' string,', 'string'],
            'union of two classes'      => [' Foo | Bar;', null],
            'function type'             => [' (a: string) => void,', null],
            'object literal type'       => [' { a: string };', null],
            'typeof'                    => [' typeof foo;', null],
            'empty'                     => ['', null],
        ];
    }

    #[DataProvider('annotations')]
    public function test_annotation(string $text, ?string $expected): void
    {
        $this->assertSame($expected, TypeScriptTypeScanner::annotation($text));
    }

    public function test_parameters_cover_modifiers_defaults_decorators_and_untyped_names(): void
    {
        $parameters = TypeScriptTypeScanner::parameters(
            "constructor(private readonly users: UserService, @Inject(TOKEN) cache: Cache = make(), plain, cb: (x: number) => void, ...rest: string[])"
        );

        $this->assertSame(
            [
                ['name' => 'users', 'type' => 'UserService', 'promoted' => true],
                ['name' => 'cache', 'type' => 'Cache', 'promoted' => false],
                ['name' => 'plain', 'type' => null, 'promoted' => false],
                ['name' => 'cb', 'type' => null, 'promoted' => false],
                ['name' => 'rest', 'type' => 'Array', 'promoted' => false],
            ],
            $parameters
        );
    }

    public function test_signature_text_stops_at_the_body_or_the_arrow(): void
    {
        $lines = [
            1 => 'export const f = async (a: Map<string, Foo>,',
            2 => '  b: Bar): Promise<void> => {',
            3 => '  const x: Baz = make();',
            4 => '};',
        ];

        $signature = TypeScriptTypeScanner::signatureText($lines, 1, 4);

        $this->assertStringContainsString('b: Bar', $signature);
        $this->assertStringNotContainsString('Baz', $signature);
        $this->assertSame(
            [['name' => 'a', 'type' => 'Map', 'promoted' => false], ['name' => 'b', 'type' => 'Bar', 'promoted' => false]],
            TypeScriptTypeScanner::parameters($signature)
        );
    }

    public function test_local_variables_mark_a_name_declared_with_two_types_as_ambiguous(): void
    {
        $types = TypeScriptTypeScanner::localVariables(
            "const a: Foo = x();\nconst b = new Bar();\nlet c: Foo;\n{ const c = new Baz(); }\nconst { d } = y();"
        );

        $this->assertEquals(['a' => 'Foo', 'b' => 'Bar', 'c' => null], $types);
    }

    public function test_typed_property_ignores_methods_and_untyped_members(): void
    {
        $this->assertSame(['name' => 'svc', 'type' => 'Svc'], TypeScriptTypeScanner::typedProperty('  private readonly svc: Svc;'));
        $this->assertSame(['name' => 'svc', 'type' => 'Svc'], TypeScriptTypeScanner::typedProperty('  svc!: Svc'));
        $this->assertNull(TypeScriptTypeScanner::typedProperty('  run(a: string): void {'));
        $this->assertNull(TypeScriptTypeScanner::typedProperty('  count = 1;'));
    }
}
