<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Infrastructure\Analyzer\TypeScriptNamespaceScope;
use PHPUnit\Framework\TestCase;

final class TypeScriptNamespaceScopeTest extends TestCase
{
    public function test_nested_namespaces_qualify_modules_and_symbol_keys_until_closed(): void
    {
        $scope = new TypeScriptNamespaceScope();

        self::assertTrue($scope->declares('export namespace Api.Internal {', 0, 1));
        self::assertFalse($scope->afterDepth(1));
        self::assertSame('src.client.~namespace~.Api.Internal', $scope->module('src.client'));
        self::assertSame('Api.Internal::run', $scope->symbolKey('run'));
        self::assertTrue($scope->allowsDeclarationAt(1));

        self::assertSame('typescript:inner', $scope->resolve(['Api.Internal::run' => 'typescript:inner'], 'run'));
        self::assertSame('typescript:outer', $scope->resolve(['other' => 'typescript:outer'], 'other'));

        $scope->afterDepth(0);
        self::assertSame('src.client', $scope->module('src.client'));
        self::assertFalse($scope->allowsDeclarationAt(1));
    }

    public function test_header_whose_brace_comes_after_comments_on_the_next_lines(): void
    {
        $scope = new TypeScriptNamespaceScope();

        self::assertTrue($scope->declares("declare module 'pkg'", 0, 0));
        self::assertNull($scope->prepareLine('  /* still'));
        self::assertNull($scope->prepareLine('     header */'));
        self::assertSame('{', $scope->prepareLine('{ // opens'));
        self::assertTrue($scope->afterDepth(1));
        self::assertSame('m.~namespace~.pkg', $scope->module('m'));
    }

    public function test_trailing_comment_of_an_opening_header_is_removed(): void
    {
        $scope = new TypeScriptNamespaceScope();

        self::assertSame('namespace A { ', $scope->prepareLine('namespace A { /* note */'));
        self::assertSame('const x = 1;', $scope->prepareLine('const x = 1;'));
    }

    public function test_namespace_header_below_a_function_body_is_not_a_scope(): void
    {
        $scope = new TypeScriptNamespaceScope();

        self::assertTrue($scope->declares('namespace Hidden {', 1, 2));
        self::assertSame('m', $scope->module('m'));
        self::assertFalse($scope->declares('const a = 1;', 0, 0));
    }
}
