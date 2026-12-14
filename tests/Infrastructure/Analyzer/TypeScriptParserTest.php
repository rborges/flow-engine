<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\TypeScriptParser;
use PHPUnit\Framework\TestCase;

final class TypeScriptParserTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/ts-parser-test-' . uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function createTempFile(string $name, string $content): string
    {
        $path = $this->tempDir . '/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
        return $path;
    }

    private function makeParser(string $language = 'typescript'): TypeScriptParser
    {
        return new TypeScriptParser(new DefaultNodeFactory(), $this->tempDir, $language);
    }

    // -------------------------------------------------------------------------

    public function test_detects_class_with_methods(): void
    {
        $file = $this->createTempFile('user.service.ts', <<<'TS'
export class UserService {
    getUser(id: string): User {
        return this.repo.find(id);
    }

    createUser(data: CreateUserDto): User {
        return this.repo.save(data);
    }
}
TS);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        self::assertContains('typescript:user%2Eservice.UserService::getUser', $ids);
        self::assertContains('typescript:user%2Eservice.UserService::createUser', $ids);
    }

    public function test_ignores_classes_declared_inside_callbacks(): void
    {
        $file = $this->createTempFile('scope.test.ts', <<<'TS'
describe('scope', () => {
    class MockAudioContext {
        resume(): void {}
    }
});

export class RealService {
    run(): void {}
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);

        self::assertContains('typescript:scope%2Etest.RealService::run', $ids);
        self::assertNotContains('typescript:scope%2Etest.MockAudioContext::resume', $ids);
    }

    public function test_does_not_attribute_local_class_edges_to_the_enclosing_method(): void
    {
        $file = $this->createTempFile('local-class.ts', <<<'TS'
export class RealService {
    run(): void {
        class FakeClient {
            request(): void {
                fetch('/fake-only');
            }
        }
        fetch('/real');
    }
}
TS);

        $result = $this->makeParser()->parse($file);
        $targets = array_map(static fn($edge): string => $edge->to(), $result['edges']);

        self::assertNotContains('http:GET:/fake-only', $targets);
        self::assertContains('http:GET:/real', $targets);
    }

    public function test_lexical_trivia_does_not_change_class_scope_and_class_brace_may_follow(): void
    {
        $file = $this->createTempFile('lexical.ts', <<<'TS'
const stringMarker = "{";
const templateMarker = `}`;
const regexMarker = /[{}]/;
const concatenatedRegex = '' + /\{/;
false && ((...args: unknown[]) => args)(.../\}/);
/* { unmatched comment brace */
export class Service
{
    run(): void {
        if ((true)) /\}/.test('value');
    }
    afterElse(): void {
        if (true) useValue(); else /\}/.test('value');
    }
    afterDo(): void {
        do /\}/.test('value'); while (condition);
    }
    async afterForAwait(): Promise<void> {
        for await (const value of values) /\}/.test(value);
    }
    second(): void {}
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);

        self::assertContains('typescript:lexical.Service::run', $ids);
        self::assertContains('typescript:lexical.Service::afterElse', $ids);
        self::assertContains('typescript:lexical.Service::afterDo', $ids);
        self::assertContains('typescript:lexical.Service::afterForAwait', $ids);
        self::assertContains('typescript:lexical.Service::second', $ids);
    }

    public function test_division_after_object_literal_does_not_hide_following_methods(): void
    {
        $file = $this->createTempFile('object-division.ts', <<<'TS'
export class Service {
    inline(): void { const ratio = <number><unknown>{value: 2} / 2; }
    functionExpression(): void { const ratio = function () {} / 2; }
    complexFunctionExpression(): void { const ratio = function ({value = makeDefault()}: {value?: number}) {} / 2; }
    typedFunctionExpression(): void { const ratio = function (value: {run(): void;}) {} / 2; }
    genericFunctionExpression(): void { const ratio = function <T>(value: T) {} / 2; }
    classExpression(): void { const ratio = class {} / 2; }
    genericClassExpression(): void { const ratio = class Box<T> {} / 2; }
    arrowExpression(): void { const ratio = (() => {}) / 2; }
    unaryObjectExpression(): void { const ratio = void {} / 2; }
    multilineFunctionExpression(): void {
        const ratio = function
        ({value = makeDefault()}: {value?: number}) {} / 2; }
    multiline(): void {
        const ratio = {
            value: 2,
        }
        / 2;
    }
    after(): void {}
}
TS);

        $methods = array_map(
            static fn($node): string => $node->method(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertContains('inline', $methods);
        self::assertContains('functionExpression', $methods);
        self::assertContains('complexFunctionExpression', $methods);
        self::assertContains('typedFunctionExpression', $methods);
        self::assertContains('genericFunctionExpression', $methods);
        self::assertContains('classExpression', $methods);
        self::assertContains('genericClassExpression', $methods);
        self::assertContains('arrowExpression', $methods);
        self::assertContains('unaryObjectExpression', $methods);
        self::assertContains('multilineFunctionExpression', $methods);
        self::assertContains('multiline', $methods);
        self::assertContains('after', $methods);
    }

    public function test_regex_after_closed_block_does_not_change_class_scope(): void
    {
        $file = $this->createTempFile('block-regex.ts', <<<'TS'
export class Service {
    run(): void {
        if (condition) {}
        /\}/.test(value);
    }
    after(): void {}
}
TS);

        $methods = array_map(
            static fn($node): string => $node->method(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertContains('run', $methods);
        self::assertContains('after', $methods);
    }

    public function test_nested_constructs_do_not_contaminate_regex_after_a_block(): void
    {
        $file = $this->createTempFile('nested-construct-regex.ts', <<<'TS'
export class Service {
    run(): void {
        function inner(callback = function () {}) {}
        const previous = function () {}
        if (condition) {}
        /\}/.test(value);
    }
    after(): void {}
}
TS);

        $methods = array_map(
            static fn($node): string => $node->method(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertContains('run', $methods);
        self::assertContains('after', $methods);
    }

    public function test_asi_control_keywords_allow_a_regex_statement(): void
    {
        $file = $this->createTempFile('asi-regex.js', <<<'JS'
export class Service {
    run() {
        debugger
        /}/.test(value)
        loop: while (condition) {
            break loop
            /}/.test(value)
        }
    }
    after() {}
}
JS);

        $methods = array_map(
            static fn($node): string => $node->method(),
            $this->makeParser('javascript')->parse($file)['nodes'],
        );

        self::assertContains('run', $methods);
        self::assertContains('after', $methods);
    }

    public function test_quotes_in_jsx_text_do_not_change_following_scope(): void
    {
        $file = $this->createTempFile('jsx-text.tsx', <<<'TSX'
export function Component() {
    return <div>`'"{format("}")}<Widget title="}" /><span>`'"</span>{format('}')}</div>;
}
export class Service {
    run(): void {}
}
TSX);

        $ids = array_map(
            static fn($node): string => $node->id(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertContains('typescript:jsx-text::Component', $ids);
        self::assertContains('typescript:jsx-text.Service::run', $ids);
    }

    public function test_nested_template_literals_do_not_change_following_scope(): void
    {
        $file = $this->createTempFile('nested-template.ts', <<<'TS'
export function first() {
    const value = `${true ? `}` : "ok"}`;
    const opening = `${true ? `{` : "ok"}`;
    const multiline = `${
        true ? `{` : "ok"
    }`;
    return value + opening + multiline;
}
export class Next {
    run(): void {}
}
TS);

        $ids = array_map(
            static fn($node): string => $node->id(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertContains('typescript:nested-template::first', $ids);
        self::assertContains('typescript:nested-template.Next::run', $ids);
    }

    public function test_multiline_generic_method_is_not_dropped(): void
    {
        $file = $this->createTempFile('generic-method.ts', <<<'TS'
export class Service {
    map<
        T extends Record<string, unknown>
    >(value: T): T {
        return value;
    }

    after(): void {}
}
TS);

        $methods = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $methods[$node->method()] = $node;
        }

        self::assertArrayHasKey('map', $methods);
        self::assertSame(2, $methods['map']->line());
        self::assertSame(6, $methods['map']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $methods);
    }

    public function test_relational_comparison_does_not_leave_generic_depth_open(): void
    {
        $file = $this->createTempFile('relational-comparison.ts', <<<'TS'
export class Service {
    first() {
        value < limit;
        if (ok) { value++; }
        /}/.test(value);
    }

    after() {}
}
TS);

        $methods = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $methods[$node->method()] = $node;
        }

        self::assertSame(6, $methods['first']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $methods);
    }

    public function test_asi_relational_comparison_does_not_leave_generic_depth_open(): void
    {
        $file = $this->createTempFile('asi-relational-comparison.ts', <<<'TS'
export class Service {
    first() {
        value < limit
        if (ok) { value++; }
        /}/.test(value);
    }

    after() {}
}
TS);

        $methods = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $methods[$node->method()] = $node;
        }

        self::assertSame(6, $methods['first']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $methods);
    }

    public function test_multiline_logical_comparison_does_not_leave_generic_depth_open(): void
    {
        $file = $this->createTempFile('logical-relational-comparison.ts', <<<'TS'
export class Service {
    first() {
        value < limit
            && active
        other < cap
            || fallback
        flags < allowed
            & mask
        options < defaults
            | override
        if (ok) { value++; }
        /}/.test(value);
    }

    after() {}
}
TS);

        $methods = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $methods[$node->method()] = $node;
        }

        self::assertSame(13, $methods['first']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $methods);
    }

    public function test_generic_call_is_not_treated_as_jsx(): void
    {
        $file = $this->createTempFile('generic-call.tsx', <<<'TS'
export function first() {
    const value = parse<Result>("}");
    return value;
}
export class Next {
    run(): void {}
}
TS);

        $nodes = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertSame(4, $nodes['first']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('run', $nodes);
    }

    public function test_type_assertion_in_ts_is_not_treated_as_jsx(): void
    {
        $file = $this->createTempFile('type-assertion.ts', <<<'TS'
export class Service {
    first(): void { const value = <string>"}"; }
    after(): void {}
}
TS);

        $methods = array_map(
            static fn($node): string => $node->method(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertSame(['first', 'after'], $methods);
    }

    public function test_exported_generic_function_is_not_dropped(): void
    {
        $file = $this->createTempFile('generic-function.ts', <<<'TS'
export function identity<T>(value: T): T {
    return value;
}
export function after(): void {}
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertSame(3, $nodes['identity']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
        self::assertContains('identity', array_map(
            static fn($symbol): string => $symbol->name,
            $result['symbols'],
        ));
    }

    public function test_type_literal_in_generic_constraint_is_not_a_method_body(): void
    {
        $file = $this->createTempFile('generic-constraint.ts', <<<'TS'
export class Service {
    map<
        T extends { key: string }
    >(value: T): T {
        return value;
    }
    after(): void {}
}
TS);

        $nodes = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertSame(6, $nodes['map']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
    }

    public function test_multiline_generic_method_keeps_union_and_intersection_constraints(): void
    {
        $file = $this->createTempFile('generic-union-intersection.ts', <<<'TS'
export class Service {
    map<
        T extends { key: string }
            & ({ id: number } | { slug: string })
    >(value: T): T {
        return value;
    }
    after(): void {}
}
TS);

        $nodes = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertSame(7, $nodes['map']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
    }

    public function test_non_exported_generic_function_keeps_symbol_and_call_edge(): void
    {
        $file = $this->createTempFile('generic-helper.ts', <<<'TS'
function helper<T extends { id: string }>(value: T): T {
    return value;
}
export function caller() {
    return helper({ id: "x" });
}
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertSame(3, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('caller', $nodes);
        self::assertContains('helper', array_map(
            static fn($symbol): string => $symbol->name,
            $result['symbols'],
        ));
        self::assertContains($nodes['helper']->id(), array_map(
            static fn($edge): string => $edge->to(),
            $result['edges'],
        ));
    }

    public function test_generic_arrow_functions_become_nodes_and_keep_edges(): void
    {
        $file = $this->createTempFile('generic-arrows.tsx', <<<'TSX'
export const identity = <T,>(value: T): T => value;
const helper = <T extends { id: string }>(value: T): T => value;
export function caller() {
    return identity(helper({ id: "x" }));
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $targets = array_map(static fn($edge): string => $edge->to(), $result['edges']);

        self::assertSame(1, $nodes['identity']->metadata()['endLine'] ?? null);
        self::assertSame(2, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('caller', $nodes);
        self::assertContains($nodes['identity']->id(), $targets);
        self::assertContains($nodes['helper']->id(), $targets);
    }

    public function test_multiline_generic_arrows_in_tsx_keep_scope_and_edges(): void
    {
        $file = $this->createTempFile('multiline-generic-arrows.tsx', <<<'TSX'
function helper(): void {}
export const load = <T extends
    { id: string }
>(value: T): T => {
    helper();
    fetch('/top-real');
    return value;
};
export class Service {
    save = <T extends
        { id: string }
    >(value: T): T => {
        helper();
        fetch('/class-real');
        return value;
    };
    after(): void { helper(); }
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertSame(8, $nodes['load']->metadata()['endLine'] ?? null);
        self::assertSame(16, $nodes['save']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
        self::assertContains([$nodes['load']->id(), $nodes['helper']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['save']->id(), $nodes['helper']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['load']->id(), 'http:GET:/top-real', 'http_call'], $edges);
        self::assertContains([$nodes['save']->id(), 'http:GET:/class-real', 'http_call'], $edges);
    }

    public function test_nested_and_modified_multiline_generic_arrows_in_tsx_keep_scope_and_edges(): void
    {
        $file = $this->createTempFile('nested-modified-generic-arrows.tsx', <<<'TSX'
function helper(): void {}
export function outer() {
    let inner = <T extends
        { id: string }
    >(value: T): T => value;
    helper();
    fetch('/outer-real');
    return inner;
}
export class Service {
    protected static override save = async <T extends
        { id: string }
    >(value: T): Promise<T> => {
        helper();
        fetch('/class-real');
        return value;
    };
    after(): void { helper(); }
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertSame(9, $nodes['outer']->metadata()['endLine'] ?? null);
        self::assertSame(17, $nodes['save']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
        self::assertContains([$nodes['outer']->id(), $nodes['helper']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['outer']->id(), 'http:GET:/outer-real', 'http_call'], $edges);
        self::assertContains([$nodes['save']->id(), $nodes['helper']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['save']->id(), 'http:GET:/class-real', 'http_call'], $edges);
    }

    public function test_generic_class_arrow_property_keeps_its_body_scope(): void
    {
        $file = $this->createTempFile('generic-property.tsx', <<<'TSX'
export class Service {
    load = <T,>(value: T) => {
        return fetch("/items");
    }
    after(): void {}
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertSame(4, $nodes['load']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
        self::assertContains('http:GET:/items', array_map(
            static fn($edge): string => $edge->to(),
            $result['edges'],
        ));
    }

    public function test_multiline_class_arrow_property_keeps_exact_scope_and_edges(): void
    {
        $file = $this->createTempFile('class-expression-property.ts', <<<'TS'
function inside(): void {}
function after(): void {}
class Service {
    task = () =>
        inside()
}
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(5, $nodes['task']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['task']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['task']->id(), $nodes['after']->id()], $edges);
        self::assertNotContains(
            'typescript:class-expression-property.Service::inside',
            array_map(static fn($edge): string => $edge->from(), $result['edges']),
        );
    }

    public function test_multiline_non_arrow_assignments_do_not_become_nodes(): void
    {
        $file = $this->createTempFile('non-arrows.ts', <<<'TS'
export const computed = (
    left + right
);
const asserted = <
    Result
>value;
const functionalAssertion = <
    (value: string) => number
>callback;
export const mapped = (
    items.map(item => item.id)
);
export function realNode(): void {}
TS);

        $methods = array_map(
            static fn($node): string => $node->method(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertSame(['realNode'], $methods);
    }

    public function test_later_declarator_arrow_is_not_assigned_to_the_first_binding(): void
    {
        $file = $this->createTempFile('multiple-declarators.ts', <<<'TS'
function target(): void {}
const first = (source), second = () => {
    target();
    fetch('/wrong');
};
function after(): void {
    target();
    fetch('/after');
}
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertArrayNotHasKey('first', $nodes);
        self::assertNotContains('http:GET:/wrong', array_column($edges, 1));
        self::assertContains([$nodes['after']->id(), $nodes['target']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['after']->id(), 'http:GET:/after', 'http_call'], $edges);
    }

    public function test_generic_class_arrow_properties_accept_modifiers(): void
    {
        $file = $this->createTempFile('generic-modifiers.ts', <<<'TS'
export class Service {
    public load = async <T,>(value: T): Promise<T> => Promise.resolve(value);
    private readonly save = <T,>(value: T): T => value;
    protected static override replace = <T,>(value: T): T => value;
}
TS);

        $methods = array_map(
            static fn($node): string => $node->method(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertSame(['load', 'save', 'replace'], $methods);
    }

    public function test_auto_accessor_arrow_property_becomes_a_node_with_edges(): void
    {
        $file = $this->createTempFile('accessor-arrow.ts', <<<'TS'
function inner(): void {}
export class Service {
    public accessor run = () => inner();
}
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertArrayHasKey('run', $nodes);
        self::assertContains(
            [$nodes['run']->id(), $nodes['inner']->id()],
            array_map(static fn($edge): array => [$edge->from(), $edge->to()], $result['edges']),
        );
    }

    public function test_function_type_in_arrow_signature_does_not_open_the_body(): void
    {
        $file = $this->createTempFile('function-type-parameter.ts', <<<'TS'
function first(): void {}
function second(): void {}
const helper = (
    callback: (value: string) => string,
) => {
    first();
    second();
};
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(8, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['helper']->id(), $nodes['first']->id()], $edges);
        self::assertContains([$nodes['helper']->id(), $nodes['second']->id()], $edges);
    }

    public function test_multiline_arrow_body_with_asi_does_not_leak_edges(): void
    {
        $file = $this->createTempFile('asi-expression-arrow.ts', <<<'TS'
function inside(): void {}
function after(): void {}
const helper = () =>
    inside()
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(4, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['helper']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['helper']->id(), $nodes['after']->id()], $edges);
    }

    public function test_arrow_started_on_declaration_tracks_multiline_call_and_return_type_literal(): void
    {
        $file = $this->createTempFile('declaration-expression-arrow.ts', <<<'TS'
function inside(): object { return {}; }
function after(): void {}
function invoke(value: object): object { return value; }
const multiline = () => invoke(
    inside()
)
const typed = (): { value: number } => inside()
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(6, $nodes['multiline']->metadata()['endLine'] ?? null);
        self::assertSame(7, $nodes['typed']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['multiline']->id(), $nodes['inside']->id()], $edges);
        self::assertContains([$nodes['typed']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['typed']->id(), $nodes['after']->id()], $edges);
    }

    public function test_asi_lookahead_skips_trivia_and_keeps_delimiter_continuation(): void
    {
        $file = $this->createTempFile('asi-delimiter-continuation.ts', <<<'TS'
function inside(): number { return 1; }
function after(): void {}
function invoke(callback: () => number): number { return callback(); }
const helper = () =>
    invoke
    // continuation trivia
    (() => inside())
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(7, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['helper']->id(), $nodes['invoke']->id()], $edges);
        self::assertContains([$nodes['helper']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['helper']->id(), $nodes['after']->id()], $edges);
    }

    public function test_template_literal_expression_body_keeps_exact_scope_and_edges(): void
    {
        $file = $this->createTempFile('template-expression-arrow.ts', <<<'TS'
function inside(): number { return 1; }
function after(): void {}
const literal = () =>
    `literal`
const tagged = () =>
    String.raw
    `value ${inside()}`
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(4, $nodes['literal']->metadata()['endLine'] ?? null);
        self::assertSame(7, $nodes['tagged']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['tagged']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['literal']->id(), $nodes['after']->id()], $edges);
        self::assertNotContains([$nodes['tagged']->id(), $nodes['after']->id()], $edges);
    }

    public function test_multiline_template_class_arrow_keeps_exact_scope_and_edges(): void
    {
        $file = $this->createTempFile('class-template-expression.ts', <<<'TS'
function inside(): number { return 1; }
function after(): void {}
class Service {
    task = () => `hello
plain ${inside()}
world`
}
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(6, $nodes['task']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['task']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['task']->id(), $nodes['after']->id()], $edges);
    }

    public function test_block_comment_lookahead_does_not_extend_arrow_expression(): void
    {
        $file = $this->createTempFile('block-comment-expression.ts', <<<'TS'
function inside(): void {}
function after(): void {}
const source = () =>
    inside() /*
    ( comment text
    */
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(4, $nodes['source']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['source']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['source']->id(), $nodes['after']->id()], $edges);
    }

    public function test_backtick_in_comment_does_not_end_arrow_expression(): void
    {
        $file = $this->createTempFile('comment-backtick-arrow.ts', <<<'TS'
function target(): void {}
function after(): void {}
const source = () =>
    // Use `target` here.
    target()
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(5, $nodes['source']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['source']->id(), $nodes['target']->id()], $edges);
        self::assertNotContains([$nodes['source']->id(), $nodes['after']->id()], $edges);
    }

    public function test_await_on_its_own_line_continues_arrow_expression(): void
    {
        $file = $this->createTempFile('await-expression-arrow.ts', <<<'TS'
function inside(): Promise<number> { return Promise.resolve(1); }
function after(): void {}
const helper = async () =>
    await
    inside()
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(5, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['helper']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['helper']->id(), $nodes['after']->id()], $edges);
    }

    public function test_optional_multiline_call_emits_callee_edge(): void
    {
        $file = $this->createTempFile('optional-multiline-call.ts', <<<'TS'
function invoke(callback: () => number): number { return callback(); }
function inside(): number { return 1; }
function after(): void {}
const helper = () =>
    invoke
    ?.(() => inside())
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(6, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['helper']->id(), $nodes['invoke']->id()], $edges);
        self::assertContains([$nodes['helper']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['helper']->id(), $nodes['after']->id()], $edges);
    }

    public function test_non_null_assertion_continues_arrow_expression(): void
    {
        $file = $this->createTempFile('non-null-expression-arrow.ts', <<<'TS'
function inside(): object { return {}; }
function after(): void {}
const helper = () =>
    inside()
    !.toString()
after()
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(5, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['helper']->id(), $nodes['inside']->id()], $edges);
        self::assertNotContains([$nodes['helper']->id(), $nodes['after']->id()], $edges);
    }

    public function test_multiline_arrow_body_has_exact_scope_and_edges(): void
    {
        $file = $this->createTempFile('multiline-expression-arrow.ts', <<<'TS'
function transform<T>(value: T): T { return value; }
function consume(value: unknown): void {}
const helper = <T>(
    value: T,
) =>
    transform(value);
consume(helper(1));
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to()],
            $result['edges'],
        );

        self::assertSame(6, $nodes['helper']->metadata()['endLine'] ?? null);
        self::assertContains([$nodes['helper']->id(), $nodes['transform']->id()], $edges);
        self::assertNotContains([$nodes['helper']->id(), $nodes['consume']->id()], $edges);
    }

    public function test_single_line_arrow_body_emits_its_call_edge(): void
    {
        $file = $this->createTempFile('single-line-expression-arrow.ts', <<<'TS'
function transform<T>(value: T): T { return value; }
const helper = <T>(value: T): T => transform(value);
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertContains(
            [$nodes['helper']->id(), $nodes['transform']->id()],
            array_map(static fn($edge): array => [$edge->from(), $edge->to()], $result['edges']),
        );
    }

    public function test_multiline_arrow_return_type_literal_gets_real_endline(): void
    {
        $file = $this->createTempFile('arrow-return-type.ts', <<<'TS'
export const build = (
    value: string
): {
    value: string;
} => ({
    value,
});
export function after(): void {}
TS);

        $nodes = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertSame(7, $nodes['build']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
    }

    public function test_jsx_closing_tags_do_not_hide_following_nodes(): void
    {
        $file = $this->createTempFile('component.tsx', <<<'TSX'
export function Component() {
    return (
        <section>
            <div>content</div>
        </section>
    );
}

export class Service {
    run(): void {}
}
TSX);

        $ids = array_map(
            static fn($node): string => $node->id(),
            $this->makeParser()->parse($file)['nodes'],
        );

        self::assertContains('typescript:component::Component', $ids);
        self::assertContains('typescript:component.Service::run', $ids);
    }

    public function test_declarations_inside_comments_do_not_become_nodes_or_symbols(): void
    {
        $file = $this->createTempFile('commented.ts', <<<'TS'
/*
export function ghostFunction(): void {}
*/
export class Service {
    /*
    ghostMethod(): void {}
    */
    realMethod(): void {}
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);
        $symbolNames = array_map(static fn($symbol): string => $symbol->name, $result['symbols']);

        self::assertSame(['typescript:commented.Service::realMethod'], $ids);
        self::assertNotContains('ghostFunction', $symbolNames);
    }

    public function test_does_not_treat_indented_function_calls_as_class_methods(): void
    {
        $file = $this->createTempFile('calls.ts', <<<'TS'
class ApiService {
    request(): void {
        if (true) {
            reportClientFailure('first')
            reportClientFailure('second')
        }
    }
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);

        self::assertSame(['typescript:calls.ApiService::request'], $ids);
    }


    public function test_keeps_classes_declared_in_namespaces(): void
    {
        $file = $this->createTempFile('namespace.ts', <<<'TS'
export namespace Api {
    export class Client {
        fetch(): void {}
    }
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);

        self::assertContains('typescript:namespace.~namespace~.Api.Client::fetch', $ids);
    }

    public function test_namespace_identity_disambiguates_siblings_and_nested_namespaces(): void
    {
        $file = $this->createTempFile('namespaces.ts', <<<'TS'
namespace Api {
    export class Client {
        fetch(): void {}
    }
    namespace Internal {
        export class Client {
            fetch(): void {}
        }
    }
}
namespace Admin {
    export class Client {
        fetch(): void {}
    }
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);

        self::assertContains('typescript:namespaces.~namespace~.Api.Client::fetch', $ids);
        self::assertContains('typescript:namespaces.~namespace~.Api.Internal.Client::fetch', $ids);
        self::assertContains('typescript:namespaces.~namespace~.Admin.Client::fetch', $ids);
        self::assertCount(3, array_unique($ids));
    }

    public function test_supports_ambient_and_dotted_namespaces(): void
    {
        $file = $this->createTempFile('ambient.d.ts', <<<'TS'
declare namespace API {
    export class Client {
        fetch(): void;
    }
}
namespace Company.Internal {
    export class Client {
        fetch(): void {}
    }
}
declare module "pkg/sub" {
    export class Client {
        run(): void {}
    }
}
module Legacy {
    export class Client {
        run(): void {}
    }
}
declare global {
    class AmbientClient {
        boot(): void;
    }
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);

        self::assertContains('typescript:ambient%2Ed.~namespace~.API.Client::fetch', $ids);
        self::assertContains('typescript:ambient%2Ed.~namespace~.Company.Internal.Client::fetch', $ids);
        self::assertContains('typescript:ambient%2Ed.~namespace~.pkg%2Fsub.Client::run', $ids);
        self::assertContains('typescript:ambient%2Ed.~namespace~.Legacy.Client::run', $ids);
        self::assertContains('typescript:ambient%2Ed.AmbientClient::boot', $ids);
    }

    public function test_namespace_identity_survives_a_module_block_on_the_next_line(): void
    {
        $file = $this->createTempFile('next-line.ts', <<<'TS'
export function run(): void {}

namespace A
/* comment between declaration and block */
{
    export function run(): void {}
}

namespace B
/* multi-line
 * comment
 */ { /* trailing comment after the namespace block opener
    export class Ghost {
        leaked(): void {}
    }
 */
    export function run(): void {}
}

namespace C { /* same-line namespace comment starts
    export class Ghost {
        leaked(): void {}
    }
 */
    export function run(): void {}
}

namespace Empty { /* comment opens and closes here */ }
export function afterEmptyNamespace(): void {}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);

        self::assertContains('typescript:next-line::run', $ids);
        self::assertContains('typescript:next-line.~namespace~.A::run', $ids);
        self::assertContains('typescript:next-line.~namespace~.B::run', $ids);
        self::assertNotContains('typescript:next-line.~namespace~.B.Ghost::leaked', $ids);
        self::assertContains('typescript:next-line.~namespace~.C::run', $ids);
        self::assertNotContains('typescript:next-line.~namespace~.C.Ghost::leaked', $ids);
        self::assertContains('typescript:next-line::afterEmptyNamespace', $ids);
        self::assertNotContains('typescript:next-line.~namespace~.Empty::afterEmptyNamespace', $ids);
        self::assertCount(5, array_unique($ids));
    }

    public function test_namespace_identity_disambiguates_exported_functions_and_local_calls(): void
    {
        $file = $this->createTempFile('namespace-functions.ts', <<<'TS'
namespace Api {
    export function helper(): void {}
    export function run(): void {
        helper();
    }
}
namespace Admin {
    export function helper(): void {}
    export function run(): void {
        helper();
    }
}
TS);

        $result = $this->makeParser()->parse($file);
        $ids = array_map(static fn($node): string => $node->id(), $result['nodes']);
        $callTargets = array_map(
            static fn($edge): string => $edge->to(),
            array_filter($result['edges'], static fn($edge): bool => $edge->type() === 'ts_call')
        );

        self::assertContains('typescript:namespace-functions.~namespace~.Api::helper', $ids);
        self::assertContains('typescript:namespace-functions.~namespace~.Api::run', $ids);
        self::assertContains('typescript:namespace-functions.~namespace~.Admin::helper', $ids);
        self::assertContains('typescript:namespace-functions.~namespace~.Admin::run', $ids);
        self::assertCount(4, array_unique($ids));
        self::assertContains('typescript:namespace-functions.~namespace~.Api::helper', $callTargets);
        self::assertContains('typescript:namespace-functions.~namespace~.Admin::helper', $callTargets);
    }

    public function test_namespace_boundary_cannot_collide_with_a_module_path(): void
    {
        $namespacedFile = $this->createTempFile('src/client.ts', <<<'TS'
namespace Api {
    export class Client {
        fetch(): void {}
    }
}
TS);
        $pathFile = $this->createTempFile('src/client/~namespace~/Api.ts', <<<'TS'
export class Client {
    fetch(): void {}
}
TS);

        $namespacedId = $this->makeParser()->parse($namespacedFile)['nodes'][0]->id();
        $pathId = $this->makeParser()->parse($pathFile)['nodes'][0]->id();

        self::assertSame('typescript:src.client.~namespace~.Api.Client::fetch', $namespacedId);
        self::assertSame('typescript:src.client.%7Enamespace%7E.Api.Client::fetch', $pathId);
        self::assertNotSame($namespacedId, $pathId);
    }

    public function test_module_path_segments_with_dots_have_distinct_identities(): void
    {
        $left = $this->createTempFile('a.b/c.ts', <<<'TS'
export class Service {
    run(): void {}
}
TS);
        $right = $this->createTempFile('a/b.c.ts', <<<'TS'
export class Service {
    run(): void {}
}
TS);

        $leftId = $this->makeParser()->parse($left)['nodes'][0]->id();
        $rightId = $this->makeParser()->parse($right)['nodes'][0]->id();

        self::assertSame('typescript:a%2Eb.c.Service::run', $leftId);
        self::assertSame('typescript:a.b%2Ec.Service::run', $rightId);
        self::assertNotSame($leftId, $rightId);
    }

    public function test_nested_namespace_calls_resolve_through_lexical_ancestors(): void
    {
        $file = $this->createTempFile('lexical.ts', <<<'TS'
export function helper(): void {}
namespace A {
    export function helper(): void {}
    namespace B {
        export function run(): void {
            helper();
        }
    }
}
TS);

        $result = $this->makeParser()->parse($file);
        $runId = 'typescript:lexical.~namespace~.A.B::run';
        $targets = array_map(
            static fn($edge): string => $edge->to(),
            array_filter(
                $result['edges'],
                static fn($edge): bool => $edge->from() === $runId && $edge->type() === 'ts_call',
            ),
        );

        self::assertContains('typescript:lexical.~namespace~.A::helper', $targets);
        self::assertNotContains('typescript:lexical::helper', $targets);
    }


    public function test_detects_exported_function(): void
    {
        $file = $this->createTempFile('helpers.ts', <<<'TS'
export function formatDate(date: Date): string {
    return date.toISOString();
}

export async function fetchData(url: string): Promise<any> {
    return fetch(url);
}
TS);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        self::assertContains('typescript:helpers::formatDate', $ids);
        self::assertContains('typescript:helpers::fetchData', $ids);
    }

    public function test_detects_non_exported_main_function_as_cli_entrypoint(): void
    {
        $file = $this->createTempFile('server.ts', <<<'TS'
async function main(): Promise<void> {
    await startServer();
}
TS);

        $result = $this->makeParser()->parse($file);

        $node = $result['nodes'][0] ?? null;
        self::assertNotNull($node);
        self::assertSame('typescript:server::main', $node->id());
        self::assertSame('cli', $node->metadata()['entrypoint_type'] ?? null);
    }

    public function test_detects_route_get_export_as_http_entrypoint(): void
    {
        $file = $this->createTempFile('route.ts', <<<'TS'
export async function GET(): Promise<Response> {
    return new Response('ok');
}
TS);

        $result = $this->makeParser()->parse($file);

        $node = $result['nodes'][0] ?? null;
        self::assertNotNull($node);
        self::assertSame('typescript:route::GET', $node->id());
        self::assertSame('http', $node->metadata()['entrypoint_type'] ?? null);
        self::assertSame('GET', $node->metadata()['http_method'] ?? null);
    }

    public function test_dotted_route_filename_keeps_handler_http_semantics(): void
    {
        $file = $this->createTempFile('orders.route.ts', <<<'TS'
export function handler(): void {}
TS);

        $result = $this->makeParser()->parse($file);
        $node = $result['nodes'][0] ?? null;

        self::assertNotNull($node);
        self::assertSame('typescript:orders%2Eroute::handler', $node->id());
        self::assertSame('http', $node->metadata()['entrypoint_type'] ?? null);
    }

    public function test_nested_non_exported_function_does_not_clear_outer_edge_context(): void
    {
        $file = $this->createTempFile('server.ts', <<<'TS'
function main(): void {
    function inner(): void {}
    afterInner();
}

function afterInner(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $edgeTos = array_map(fn($e) => $e->to(), $result['edges']);
        self::assertContains('typescript:server::afterInner', $edgeTos);
    }

    public function test_node_id_includes_module_path(): void
    {
        $subDir = $this->tempDir . '/src/services';
        mkdir($subDir, 0777, true);
        $file = $subDir . '/auth.service.ts';
        file_put_contents($file, <<<'TS'
export class AuthService {
    login(username: string): void {}
}
TS);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        self::assertContains('typescript:src.services.auth%2Eservice.AuthService::login', $ids);
    }

    public function test_stores_nestjs_controller_decorator_metadata(): void
    {
        $file = $this->createTempFile('users.controller.ts', <<<'TS'
@Controller('/users')
export class UsersController {
    getAll(): User[] {
        return [];
    }
}
TS);

        $result = $this->makeParser()->parse($file);

        $nodeMap = [];
        foreach ($result['nodes'] as $node) {
            $nodeMap[$node->id()] = $node;
        }

        $node = $nodeMap['typescript:users%2Econtroller.UsersController::getAll'] ?? null;
        self::assertNotNull($node, 'Node UsersController::getAll not found');
        self::assertNotNull($node->metadata());
        self::assertSame('nestjs', $node->metadata()['framework']);
    }

    public function test_stores_route_method_decorator_metadata(): void
    {
        $file = $this->createTempFile('api.controller.ts', <<<'TS'
@Controller('/api')
export class ApiController {
    @Get('/users')
    listUsers(): User[] {
        return [];
    }
}
TS);

        $result = $this->makeParser()->parse($file);

        $nodeMap = [];
        foreach ($result['nodes'] as $node) {
            $nodeMap[$node->id()] = $node;
        }

        $node = $nodeMap['typescript:api%2Econtroller.ApiController::listUsers'] ?? null;
        self::assertNotNull($node, 'Node ApiController::listUsers not found');
        self::assertNotNull($node->metadata());
        self::assertSame('GET', $node->metadata()['http_method']);
        self::assertSame('/api/users', $node->metadata()['http_path']);
    }

    public function test_detects_fetch_as_http_call_edge(): void
    {
        $file = $this->createTempFile('api.client.ts', <<<'TS'
export async function getUsers(): Promise<any> {
    return fetch('/api/users');
}
TS);

        $result = $this->makeParser()->parse($file);

        $edgeTos = array_map(fn($e) => $e->to(), $result['edges']);
        self::assertContains('http:GET:/api/users', $edgeTos);

        $httpEdges = array_filter($result['edges'], fn($e) => $e->type() === 'http_call');
        self::assertNotEmpty($httpEdges);
    }

    public function test_detects_axios_get_as_http_call_edge(): void
    {
        $file = $this->createTempFile('data.service.ts', <<<'TS'
export async function loadProducts(): Promise<any> {
    return axios.get('/api/products');
}
TS);

        $result = $this->makeParser()->parse($file);

        $edgeTos = array_map(fn($e) => $e->to(), $result['edges']);
        self::assertContains('http:GET:/api/products', $edgeTos);
    }

    public function test_edges_ignore_lexical_literals_and_keep_executable_calls(): void
    {
        $file = $this->createTempFile('lexical-call-edges.ts', <<<'TS'
function target(): void {}
export function source(): void {
    // target(); fetch('/comment'); axios.get('/comment');
    const text = "target(); fetch('/string'); axios.get('/string')";
    const pattern = /target\(\).*fetch\('\/regex'\)/;
    const template = `target(); fetch('/template'); ${target()}`;
    fetch('/real');
    axios.get('/real');
}
TS);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertSame(1, count(array_filter(
            $edges,
            static fn(array $edge): bool => $edge === [$nodes['source']->id(), $nodes['target']->id(), 'ts_call'],
        )));
        self::assertContains([$nodes['source']->id(), 'http:GET:/real', 'http_call'], $edges);
        self::assertNotContains([$nodes['source']->id(), 'http:GET:/comment', 'http_call'], $edges);
        self::assertNotContains([$nodes['source']->id(), 'http:GET:/string', 'http_call'], $edges);
        self::assertNotContains([$nodes['source']->id(), 'http:GET:/template', 'http_call'], $edges);
        self::assertNotContains([$nodes['source']->id(), 'http:GET:/regex', 'http_call'], $edges);
    }

    public function test_edges_ignore_jsx_text_and_keep_interpolation_calls(): void
    {
        $file = $this->createTempFile('jsx-call-edges.tsx', <<<'TSX'
function target(): void {}
export function Component() {
    return <>
        <div>ação target() fetch('/phantom') axios.get('/also-phantom')</div>
        <span>{target()} {fetch('/real')} {axios.get('/also-real')}</span>
        <Button onClick={() => target()} load={() => fetch('/prop-real')} />
        <Comp render={() => <span>target() {target()}</span>} />
    </>;
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertSame(3, count(array_filter(
            $edges,
            static fn(array $edge): bool => $edge === [$nodes['Component']->id(), $nodes['target']->id(), 'ts_call'],
        )));
        self::assertContains([$nodes['Component']->id(), 'http:GET:/real', 'http_call'], $edges);
        self::assertContains([$nodes['Component']->id(), 'http:GET:/also-real', 'http_call'], $edges);
        self::assertContains([$nodes['Component']->id(), 'http:GET:/prop-real', 'http_call'], $edges);
        self::assertNotContains([$nodes['Component']->id(), 'http:GET:/phantom', 'http_call'], $edges);
        self::assertNotContains([$nodes['Component']->id(), 'http:GET:/also-phantom', 'http_call'], $edges);
    }

    public function test_assigned_jsx_is_not_misclassified_as_a_generic_arrow(): void
    {
        $file = $this->createTempFile('assigned-jsx-call-edges.tsx', <<<'TSX'
function target(): void {}
const topView = <div>A => B target() fetch('/top-phantom')</div>;
export function Component() {
    const view = <div>A => B target() fetch('/phantom')</div>;
    const widget = <Widget<Item> label="target() fetch('/also-phantom')" />;
    target();
    fetch('/real');
    return <>{view}{widget}</>;
}
export class Screen {
    view = <div>target() fetch('/property-phantom')</div>;
    after(): void { target(); }
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertArrayNotHasKey('topView', $nodes);
        self::assertArrayNotHasKey('view', $nodes);
        self::assertSame(1, count(array_filter(
            $edges,
            static fn(array $edge): bool => $edge === [$nodes['Component']->id(), $nodes['target']->id(), 'ts_call'],
        )));
        self::assertContains([$nodes['Component']->id(), 'http:GET:/real', 'http_call'], $edges);
        self::assertNotContains([$nodes['Component']->id(), 'http:GET:/phantom', 'http_call'], $edges);
        self::assertNotContains([$nodes['Component']->id(), 'http:GET:/also-phantom', 'http_call'], $edges);
        self::assertNotContains([$nodes['after']->id(), 'http:GET:/property-phantom', 'http_call'], $edges);
        self::assertNotContains('http:GET:/top-phantom', array_column($edges, 1));
    }

    public function test_function_type_arrow_does_not_close_jsx_type_arguments(): void
    {
        $file = $this->createTempFile('jsx-function-type-argument.tsx', <<<'TSX'
function target(): void {}
export function Component() {
    const view = <Widget<(value: string) => string> />;
    target();
    fetch('/inside-real');
    return view;
}
export function after() {
    target();
    fetch('/after-real');
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertContains([$nodes['Component']->id(), $nodes['target']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['Component']->id(), 'http:GET:/inside-real', 'http_call'], $edges);
        self::assertContains([$nodes['after']->id(), $nodes['target']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['after']->id(), 'http:GET:/after-real', 'http_call'], $edges);
    }

    public function test_jsx_extends_attribute_is_not_a_generic_arrow_constraint(): void
    {
        $file = $this->createTempFile('jsx-extends-attribute.tsx', <<<'TSX'
function target(): void {}
const assignedView = <Snippet extends="Base">
    (value) => target() fetch('/assigned-phantom')
</Snippet>;
const booleanView = <Snippet extends>
    (value) => target() fetch('/phantom')
</Snippet>;
const inlineSpreadView = <Snippet extends {...props}>
    (value) => target() fetch('/inline-spread-phantom')
</Snippet>;
const multilineSpreadView = <Snippet extends
    {...props}>
    (value) => target() fetch('/multiline-spread-phantom')
</Snippet>;
function after(): void {
    target();
    fetch('/after');
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertArrayNotHasKey('assignedView', $nodes);
        self::assertArrayNotHasKey('booleanView', $nodes);
        self::assertArrayNotHasKey('inlineSpreadView', $nodes);
        self::assertArrayNotHasKey('multilineSpreadView', $nodes);
        self::assertNotContains('http:GET:/assigned-phantom', array_column($edges, 1));
        self::assertNotContains('http:GET:/phantom', array_column($edges, 1));
        self::assertNotContains('http:GET:/inline-spread-phantom', array_column($edges, 1));
        self::assertNotContains('http:GET:/multiline-spread-phantom', array_column($edges, 1));
        self::assertContains([$nodes['after']->id(), $nodes['target']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['after']->id(), 'http:GET:/after', 'http_call'], $edges);
    }

    public function test_relational_comparison_in_jsx_interpolation_keeps_real_call(): void
    {
        $file = $this->createTempFile('jsx-relational-call.tsx', <<<'TSX'
function target(): void {}
export function Component(count: number, limit: number) {
    return <div>{count<limit ? target() : null}</div>;
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertContains([$nodes['Component']->id(), $nodes['target']->id(), 'ts_call'], $edges);
    }

    public function test_multiline_jsx_attribute_keeps_tag_state_and_real_calls(): void
    {
        $file = $this->createTempFile('multiline-jsx-attribute.tsx', <<<'TSX'
function target(): void {}
export function Component() {
    return <Panel title="hello
world">
        {target()}
    </Panel>;
}
export function after() {
    target();
}
TSX);

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertSame(7, $nodes['Component']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
        self::assertContains([$nodes['Component']->id(), $nodes['target']->id(), 'ts_call'], $edges);
        self::assertContains([$nodes['after']->id(), $nodes['target']->id(), 'ts_call'], $edges);
    }

    public function test_jsx_text_state_survives_long_multiline_content(): void
    {
        $longText = str_repeat('x', 5000);
        $file = $this->createTempFile(
            'long-jsx-call-edges.tsx',
            "function target(): void {}\n"
            . "export function Component() {\n"
            . "    return <div>\n"
            . "        {$longText}\n"
            . "        target() fetch('/phantom')\n"
            . "    </div>;\n"
            . "}\n",
        );

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertNotContains([$nodes['Component']->id(), $nodes['target']->id(), 'ts_call'], $edges);
        self::assertNotContains([$nodes['Component']->id(), 'http:GET:/phantom', 'http_call'], $edges);
    }

    public function test_jsx_text_state_keeps_interpolation_after_long_text_with_apostrophe(): void
    {
        $longLines = implode("\n", array_fill(0, 5, str_repeat('x', 1000)));
        $file = $this->createTempFile(
            'long-jsx-interpolation.tsx',
            "function target(): void {}\n"
            . "export function Component() {\n"
            . "    return <div>\n"
            . "{$longLines}\n"
            . "don't {target()}\n"
            . "    </div>;\n"
            . "}\n",
        );

        $result = $this->makeParser()->parse($file);
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }
        $edges = array_map(
            static fn($edge): array => [$edge->from(), $edge->to(), $edge->type()],
            $result['edges'],
        );

        self::assertContains([$nodes['Component']->id(), $nodes['target']->id(), 'ts_call'], $edges);
    }

    public function test_javascript_file_gets_javascript_language_tag(): void
    {
        $file = $this->createTempFile('utils.js', <<<'JS'
export function helper() {
    return true;
}
JS);

        $result = $this->makeParser('javascript')->parse($file);

        self::assertNotEmpty($result['nodes']);
        self::assertSame('javascript', $result['nodes'][0]->language());
    }

    public function test_handles_empty_file(): void
    {
        $file = $this->createTempFile('empty.ts', '');

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['nodes']);
        self::assertSame([], $result['edges']);
    }

    // ── Import tracking ──────────────────────────────────────────────────────

    public function test_detects_export_default_function(): void
    {
        $file = $this->createTempFile('page.tsx', <<<'TS'
export default function Page() {
    return null;
}
TS);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        self::assertContains('typescript:page::Page', $ids);
    }

    public function test_emits_virtual_import_edge_for_named_import(): void
    {
        // Create the target file so we have a real module path reference
        $subDir = $this->tempDir . '/lib';
        mkdir($subDir, 0777, true);
        $file = $this->createTempFile('page.ts', <<<'TS'
import { formatDate } from './lib/utils';

export function render(): void {
    formatDate(new Date());
}
TS);

        $result = $this->makeParser()->parse($file);

        $importEdges = array_filter(
            $result['edges'],
            fn($e) => $e->type() === 'import_call'
        );
        self::assertNotEmpty($importEdges, 'Expected at least one import_call edge');

        $tos = array_map(fn($e) => $e->to(), array_values($importEdges));
        self::assertContains('ts_import:lib.utils::formatDate', $tos);
    }

    public function test_emits_virtual_import_edge_for_default_import(): void
    {
        $file = $this->createTempFile('app.ts', <<<'TS'
import Button from './components/Button';

export function render(): void {
    Button();
}
TS);

        $result = $this->makeParser()->parse($file);

        $importEdges = array_filter($result['edges'], fn($e) => $e->type() === 'import_call');
        $tos = array_map(fn($e) => $e->to(), array_values($importEdges));
        self::assertContains('ts_import:components.Button::Button', $tos);
    }

    public function test_skips_npm_package_imports(): void
    {
        $file = $this->createTempFile('widget.ts', <<<'TS'
import { useState } from 'react';
import { QueryClient } from '@tanstack/react-query';

export function Widget(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $importEdges = array_filter($result['edges'], fn($e) => $e->type() === 'import_call');
        self::assertEmpty($importEdges, 'npm package imports must not produce import_call edges');
    }

    public function test_skips_type_only_imports(): void
    {
        $file = $this->createTempFile('typed.ts', <<<'TS'
import type { User } from './types';
import { getUser } from './api';

export function load(): void {
    getUser();
}
TS);

        $result = $this->makeParser()->parse($file);

        $importEdges = array_filter($result['edges'], fn($e) => $e->type() === 'import_call');
        $tos = array_map(fn($e) => $e->to(), array_values($importEdges));

        // type-only import must not appear
        self::assertNotContains('ts_import:types::User', $tos);
        // value import must appear
        self::assertContains('ts_import:api::getUser', $tos);
    }

    public function test_resolves_dotdot_relative_import(): void
    {
        // File is at tempDir/src/app/page.ts; imports from '../lib/utils'
        $srcDir = $this->tempDir . '/src/app';
        mkdir($srcDir, 0777, true);
        $file = $srcDir . '/page.ts';
        file_put_contents($file, <<<'TS'
import { helper } from '../lib/utils';

export function Page(): void {
    helper();
}
TS);

        $result = $this->makeParser()->parse($file);

        $importEdges = array_filter($result['edges'], fn($e) => $e->type() === 'import_call');
        $tos = array_map(fn($e) => $e->to(), array_values($importEdges));
        // ../lib/utils from src/app/ resolves to src/lib/utils
        self::assertContains('ts_import:src.lib.utils::helper', $tos);
    }

    public function test_resolves_at_slash_alias_import(): void
    {
        // @/ maps to {projectRoot}/src/
        $file = $this->createTempFile('admin.ts', <<<'TS'
import { apiClient } from '@/shared/lib/api-client';

export function Admin(): void {
    apiClient();
}
TS);

        $result = $this->makeParser()->parse($file);

        $importEdges = array_filter($result['edges'], fn($e) => $e->type() === 'import_call');
        $tos = array_map(fn($e) => $e->to(), array_values($importEdges));
        self::assertContains('ts_import:src.shared.lib.api-client::apiClient', $tos);
    }

    public function test_no_import_edges_when_file_has_no_nodes(): void
    {
        // Type-declaration-only file: has imports but no exported functions
        $file = $this->createTempFile('types.ts', <<<'TS'
import type { Config } from './config';

export type UserType = { id: string };
TS);

        $result = $this->makeParser()->parse($file);

        $importEdges = array_filter($result['edges'], fn($e) => $e->type() === 'import_call');
        self::assertEmpty($importEdges, 'No import edges without a from-node in the file');
    }

    public function test_method_endline_multiline_body(): void
    {
        $file = $this->createTempFile('multi.ts', <<<'TS'
export class Foo {
    bar(): void {
        const x = 1;
        return;
    }
}
TS);

        $result = $this->makeParser()->parse($file);

        $bar = null;
        foreach ($result['nodes'] as $node) {
            if ($node->method() === 'bar') {
                $bar = $node;
                break;
            }
        }

        self::assertNotNull($bar);
        $meta = $bar->metadata();
        self::assertIsArray($meta);
        self::assertArrayHasKey('endLine', $meta);
        self::assertSame(5, $meta['endLine']);
    }

    public function test_method_endline_inline_body(): void
    {
        $file = $this->createTempFile('inline.ts', <<<'TS'
export class Foo {
    bar(): number { return 1; }
}
TS);

        $result = $this->makeParser()->parse($file);

        $bar = null;
        foreach ($result['nodes'] as $node) {
            if ($node->method() === 'bar') {
                $bar = $node;
                break;
            }
        }

        self::assertNotNull($bar);
        $meta = $bar->metadata();
        self::assertIsArray($meta);
        self::assertArrayHasKey('endLine', $meta);
        self::assertSame(2, $meta['endLine']);
    }

    public function test_exported_function_endline(): void
    {
        $file = $this->createTempFile('export.ts', <<<'TS'
export function compute(x: number): number {
    const a = x + 1;
    return a;
}
TS);

        $result = $this->makeParser()->parse($file);

        $fn = null;
        foreach ($result['nodes'] as $node) {
            if ($node->method() === 'compute') {
                $fn = $node;
                break;
            }
        }

        self::assertNotNull($fn);
        $meta = $fn->metadata();
        self::assertIsArray($meta);
        self::assertArrayHasKey('endLine', $meta);
        self::assertSame(4, $meta['endLine']);
    }

    public function test_method_endline_multiline_signature(): void
    {
        $file = $this->createTempFile('multisig.ts', <<<'TS'
export class Foo {
    bar(
        arg: string,
        other: number,
    ): void {
        return;
    }
}
TS);

        $result = $this->makeParser()->parse($file);

        $bar = null;
        foreach ($result['nodes'] as $node) {
            if ($node->method() === 'bar') {
                $bar = $node;
                break;
            }
        }

        self::assertNotNull($bar);
        $meta = $bar->metadata();
        self::assertIsArray($meta);
        self::assertArrayHasKey('endLine', $meta);
        self::assertSame(7, $meta['endLine']);
    }

    public function test_function_endline_with_type_literal_in_signature(): void
    {
        $file = $this->createTempFile('typelit.ts', <<<'TS'
export function process(arg: { id: string },
                        other: number): void {
    return;
}
TS);

        $result = $this->makeParser()->parse($file);

        $fn = null;
        foreach ($result['nodes'] as $node) {
            if ($node->method() === 'process') {
                $fn = $node;
                break;
            }
        }

        self::assertNotNull($fn);
        $meta = $fn->metadata();
        self::assertIsArray($meta);
        self::assertArrayHasKey('endLine', $meta);
        self::assertSame(4, $meta['endLine']);
    }

    public function test_function_endline_with_multiline_return_type_literal(): void
    {
        $file = $this->createTempFile('return-type-literal.ts', <<<'TS'
export function build():
{
    value: number;
}
{
    return {value: 1};
}
TS);

        $node = $this->makeParser()->parse($file)['nodes'][0] ?? null;

        self::assertNotNull($node);
        self::assertSame('build', $node->method());
        self::assertSame(7, $node->metadata()['endLine'] ?? null);
    }

    public function test_method_endline_with_multiline_return_type_literal(): void
    {
        $file = $this->createTempFile('method-return-type-literal.ts', <<<'TS'
export class Service {
    build():
    {
        value: number;
    }
    {
        return {value: 1};
    }
    after(): void {}
}
TS);

        $nodes = [];
        foreach ($this->makeParser()->parse($file)['nodes'] as $node) {
            $nodes[$node->method()] = $node;
        }

        self::assertArrayHasKey('build', $nodes);
        self::assertSame(8, $nodes['build']->metadata()['endLine'] ?? null);
        self::assertArrayHasKey('after', $nodes);
    }

    public function test_expression_bodied_arrow_endline(): void
    {
        $file = $this->createTempFile('arrow.ts', <<<'TS'
export const compute = (x: number) => x + 1;
TS);

        $result = $this->makeParser()->parse($file);

        $fn = null;
        foreach ($result['nodes'] as $node) {
            if ($node->method() === 'compute') {
                $fn = $node;
                break;
            }
        }

        self::assertNotNull($fn);
        $meta = $fn->metadata();
        self::assertIsArray($meta);
        self::assertArrayHasKey('endLine', $meta);
        self::assertSame(1, $meta['endLine']);
    }

    // ── Symbol collection ─────────────────────────────────────────────────────

    public function test_symbols_includes_npm_import(): void
    {
        $file = $this->createTempFile('widget.ts', <<<'TS'
import { TriangleAlertIcon, AlertCircle } from 'lucide-react';
import { useState } from 'react';

export function Widget(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $names = array_map(fn($s) => $s->name, $result['symbols']);
        self::assertContains('TriangleAlertIcon', $names);
        self::assertContains('AlertCircle', $names);
        self::assertContains('useState', $names);
    }

    public function test_symbols_npm_import_sets_source_module(): void
    {
        $file = $this->createTempFile('alert.ts', <<<'TS'
import { TriangleAlertIcon } from 'lucide-react';

export function Alert(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $sym = null;
        foreach ($result['symbols'] as $s) {
            if ($s->name === 'TriangleAlertIcon') {
                $sym = $s;
                break;
            }
        }

        self::assertNotNull($sym);
        self::assertSame('import', $sym->kind);
        self::assertSame('lucide-react', $sym->sourceModule);
    }

    public function test_symbols_import_uses_local_alias_name(): void
    {
        $file = $this->createTempFile('aliased.ts', <<<'TS'
import { Foo as Bar } from 'some-lib';

export function use(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $names = array_map(fn($s) => $s->name, $result['symbols']);
        self::assertContains('Bar', $names);
        self::assertNotContains('Foo', $names);
    }

    public function test_symbols_export_function_and_export_const(): void
    {
        $file = $this->createTempFile('exports.ts', <<<'TS'
export function formatDate(date: Date): string {
    return date.toISOString();
}

export const MAX_RETRY = 3;
TS);

        $result = $this->makeParser()->parse($file);

        $byName = [];
        foreach ($result['symbols'] as $s) {
            $byName[$s->name] = $s;
        }

        self::assertArrayHasKey('formatDate', $byName);
        self::assertSame('export_function', $byName['formatDate']->kind);
        self::assertArrayHasKey('MAX_RETRY', $byName);
        self::assertSame('export_const', $byName['MAX_RETRY']->kind);
    }

    public function test_symbols_type_only_imports_are_excluded(): void
    {
        $file = $this->createTempFile('typed.ts', <<<'TS'
import type { User } from './types';
import { getUser } from './api';

export function load(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $names = array_map(fn($s) => $s->name, $result['symbols']);
        self::assertNotContains('User', $names);
        self::assertContains('getUser', $names);
    }

    public function test_symbols_mixed_default_and_named_import(): void
    {
        $file = $this->createTempFile('mixed.ts', <<<'TS'
import React, { useState, useEffect } from 'react';
import Button, { ButtonProps } from './Button';

export function App(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $names = array_map(fn($s) => $s->name, $result['symbols']);
        self::assertContains('React', $names, 'default name from mixed import must be indexed');
        self::assertContains('useState', $names, 'named import must be indexed');
        self::assertContains('useEffect', $names, 'second named import must be indexed');
        self::assertContains('Button', $names, 'default name from local mixed import must be indexed');
        self::assertContains('ButtonProps', $names, 'named import from local mixed must be indexed');
    }

    public function test_minified_single_line_parses_in_linear_time(): void
    {
        // Every `{` used to rescan the whole line prefix once per earlier
        // `function`/`class` keyword, so one bundled line took hours to parse.
        $line = '';
        for ($i = 0; $i < 150; $i++) {
            $line .= "function f$i(a,b){if(a){return g$i(b,[1,2],{k:a})}var c=class C$i{m(){return h(\"s{x}\")}};return c}";
        }
        $file = $this->createTempFile('bundle.js', $line . "\n");

        $started = hrtime(true);
        $this->makeParser('javascript')->parse($file);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertLessThan(10.0, $seconds, 'a ~14 KB single-line bundle must not take quadratic time');
    }

    public function test_code_after_a_line_longer_than_the_lookbehind_window_keeps_its_structure(): void
    {
        $entries = [];
        for ($i = 0; $i < 400; $i++) {
            $entries[] = "{id:$i,run:function(){return class{go(){return [$i]}}}}";
        }
        $file = $this->createTempFile('after-long-line.ts', 'const table = [' . implode(',', $entries) . "];\n" . <<<'TS'
function main(): void {
    helper();
}

function helper(): void {}
TS);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        $edgeTos = array_map(fn($e) => $e->to(), $result['edges']);
        self::assertContains('typescript:after-long-line::main', $ids);
        self::assertContains('typescript:after-long-line::helper', $ids);
        self::assertContains('typescript:after-long-line::helper', $edgeTos);
    }

    // -------------------------------------------------------------------------
    // Call attribution and receiver resolution (T64)
    // -------------------------------------------------------------------------

    /** @return array<int, array{string, string, string, string}> from, to, type, confidence of each edge */
    private function edgeTuples(array $result): array
    {
        return array_map(
            fn($e) => [$e->from(), $e->to(), $e->type(), $e->confidence()],
            $result['edges']
        );
    }

    public function test_this_method_call_resolves_to_the_method_of_the_same_class(): void
    {
        $file = $this->createTempFile('svc.ts', <<<'TS'
export class Service {
  get(id: string): string {
    return this.normalize(id);
  }

  normalize(id: string): string {
    return id;
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [['typescript:svc.Service::get', 'typescript:svc.Service::normalize', 'ts_call', 'resolved']],
            $this->edgeTuples($result)
        );
        self::assertSame([], $result['unresolved']);
    }

    public function test_this_call_to_a_method_the_class_does_not_declare_is_unresolved_not_an_edge(): void
    {
        $file = $this->createTempFile('inherit.ts', <<<'TS'
export class Child extends Parent {
  run(): void {
    this.fromParent();
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['edges']);
        self::assertCount(1, $result['unresolved']);
        self::assertSame('typescript:inherit.Child::run', $result['unresolved'][0]->fromNodeId);
        self::assertSame('fromParent', $result['unresolved'][0]->method);
        self::assertSame('this', $result['unresolved'][0]->receiver);
        self::assertSame(3, $result['unresolved'][0]->line);
        self::assertSame('typescript', $result['unresolved'][0]->language);
    }

    public function test_imported_call_is_attributed_to_the_method_that_makes_it_not_the_first_node(): void
    {
        $file = $this->createTempFile('user.service.ts', <<<'TS'
import { formatName } from './helpers';

export class UserService {
  getUser(id: string): string {
    return this.normalize(id);
  }

  normalize(id: string): string {
    return formatName(id);
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertEqualsCanonicalizing(
            [
                ['typescript:user%2Eservice.UserService::getUser', 'typescript:user%2Eservice.UserService::normalize', 'ts_call', 'resolved'],
                ['typescript:user%2Eservice.UserService::normalize', 'ts_import:helpers::formatName', 'import_call', 'resolved'],
            ],
            $this->edgeTuples($result)
        );
    }

    public function test_aliased_import_call_targets_the_exported_name(): void
    {
        $file = $this->createTempFile('alias.ts', <<<'TS'
import { formatName as fmt } from './helpers';

export function run(): string {
  return fmt('x');
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [['typescript:alias::run', 'ts_import:helpers::formatName', 'import_call', 'resolved']],
            $this->edgeTuples($result)
        );
    }

    public function test_imported_name_is_not_a_call_when_a_parameter_shadows_it(): void
    {
        $file = $this->createTempFile('shadow.ts', <<<'TS'
import { format } from './helpers';

export function run(format: (s: string) => string): string {
  return format('x');
}
TS);

        self::assertSame([], $this->makeParser()->parse($file)['edges']);
    }

    public function test_method_call_does_not_match_a_top_level_function_of_the_same_name(): void
    {
        $file = $this->createTempFile('same-name.ts', <<<'TS'
export function save(): void {}

export function run(repo: Repo): void {
  repo.save();
}
TS);

        self::assertSame([], $this->makeParser()->parse($file)['edges']);
    }

    public function test_this_prop_call_resolves_through_a_constructor_parameter_property(): void
    {
        $file = $this->createTempFile('ctor.ts', <<<'TS'
class Mailer {
  send(): void {}
}

export class Notifier {
  constructor(private readonly mailer: Mailer, other: Mailer) {}

  notify(): void {
    this.mailer.send();
    this.other.send();
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [['typescript:ctor.Notifier::notify', 'typescript:ctor.Mailer::send', 'ts_call', 'resolved']],
            $this->edgeTuples($result)
        );
        // `other` has no modifier: it is a plain parameter, not a property.
        self::assertCount(1, $result['unresolved']);
        self::assertSame('this.other', $result['unresolved'][0]->receiver);
    }

    public function test_this_prop_call_resolves_through_a_typed_property(): void
    {
        $file = $this->createTempFile('prop.ts', <<<'TS'
class Mailer {
  send(): void {}
}

export class Notifier {
  private mailer: Mailer | null = null;
  names: string[] = [];
  untyped = 1;

  notify(): void {
    this.mailer.send();
    this.names.push('a');
    this.untyped.toFixed();
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [['typescript:prop.Notifier::notify', 'typescript:prop.Mailer::send', 'ts_call', 'resolved']],
            $this->edgeTuples($result)
        );
        self::assertSame(['this.untyped'], array_map(fn($u) => $u->receiver, $result['unresolved']));
    }

    public function test_typed_property_of_an_imported_class_becomes_an_import_placeholder_to_that_method(): void
    {
        $file = $this->createTempFile('imported-type.ts', <<<'TS'
import { UserRepository } from './repos/user.repository';
import { Logger } from 'winston';

export class Service {
  constructor(private repo: UserRepository, private log: Logger) {}

  load(id: string): void {
    this.repo.find(id);
    this.log.info('x');
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [['typescript:imported-type.Service::load', 'ts_import:repos.user%2Erepository.UserRepository::find', 'import_call', 'resolved']],
            $this->edgeTuples($result),
            'a typed npm receiver is outside the project: neither edge nor unresolved'
        );
        self::assertSame([], $result['unresolved']);
    }

    public function test_parameter_and_local_types_resolve_the_receiver(): void
    {
        $file = $this->createTempFile('locals.ts', <<<'TS'
class Mailer {
  send(): void {}
}

export function run(mailer: Mailer, name: string): void {
  mailer.send();
  name.trim();
  const other = new Mailer();
  other.send();
  const typed: Mailer = make();
  typed.send();
}
TS);

        $result = $this->makeParser()->parse($file);

        $targets = array_map(fn($e) => $e->to(), $result['edges']);
        self::assertSame(
            array_fill(0, 3, 'typescript:locals.Mailer::send'),
            array_values(array_filter($targets, fn($to) => str_contains($to, 'Mailer::send')))
        );
        self::assertSame([], $result['unresolved']);
    }

    public function test_untyped_receiver_is_unresolved_never_an_edge(): void
    {
        $file = $this->createTempFile('untyped.ts', <<<'TS'
class Mailer {
  send(): void {}
}

export function run(client, mailer: Mailer): void {
  client.send();
  const made = build();
  made.send();
  console.log('x');
  JSON.stringify({});
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['edges']);
        self::assertSame(['client', 'made'], array_map(fn($u) => $u->receiver, $result['unresolved']));
        self::assertSame(['send', 'send'], array_map(fn($u) => $u->method, $result['unresolved']));
        self::assertSame([6, 8], array_map(fn($u) => $u->line, $result['unresolved']));
    }

    public function test_javascript_unresolved_calls_carry_the_javascript_language(): void
    {
        $file = $this->createTempFile('plain.js', <<<'JS'
export function run(client) {
  client.send();
}
JS);

        $result = $this->makeParser('javascript')->parse($file);

        self::assertCount(1, $result['unresolved']);
        self::assertSame('javascript', $result['unresolved'][0]->language);
        self::assertSame('javascript:plain::run', $result['unresolved'][0]->fromNodeId);
    }

    public function test_call_on_the_result_of_a_call_is_not_counted_as_a_receiver(): void
    {
        $file = $this->createTempFile('chain.ts', <<<'TS'
export function run(items: Item[]): void {
  build().then(done).catch(fail);
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['unresolved']);
    }

    public function test_recursion_does_not_create_a_self_edge(): void
    {
        $file = $this->createTempFile('rec.ts', <<<'TS'
export class Tree {
  walk(depth: number): void {
    this.walk(depth - 1);
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['edges']);
        self::assertSame([], $result['unresolved']);
    }

    public function test_namespace_import_call_targets_the_module_symbol(): void
    {
        $file = $this->createTempFile('ns.ts', <<<'TS'
import * as utils from './utils';

export function run(): void {
  utils.slugify('x');
}
TS);

        self::assertSame(
            [['typescript:ns::run', 'ts_import:utils::slugify', 'import_call', 'resolved']],
            $this->edgeTuples($this->makeParser()->parse($file))
        );
    }

    // -------------------------------------------------------------------------
    // export default class, re-exports, satisfies (T31)
    // -------------------------------------------------------------------------

    public function test_export_default_class_becomes_a_node_with_its_methods(): void
    {
        $file = $this->createTempFile('default.ts', <<<'TS'
export default class Foo {
  bar(): number {
    return this.baz();
  }

  baz(): number {
    return 1;
  }
}

export default abstract class Base {
  start(): void {
    this.run();
  }

  run(): void {}
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [
                'typescript:default.Foo::bar',
                'typescript:default.Foo::baz',
                'typescript:default.Base::start',
                'typescript:default.Base::run',
            ],
            array_map(fn($n) => $n->id(), $result['nodes'])
        );
        self::assertSame([], $result['diagnostics']);
        self::assertContains(
            ['typescript:default.Foo::bar', 'typescript:default.Foo::baz', 'ts_call', 'resolved'],
            $this->edgeTuples($result)
        );
    }

    public function test_anonymous_default_class_stays_a_visible_diagnostic(): void
    {
        $file = $this->createTempFile('anon.ts', "export default class extends Base {\n  run(): void {}\n}\n");

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['nodes']);
        self::assertSame([['line' => 1, 'text' => 'export default class extends Base {']], $result['diagnostics']);
    }

    public function test_re_export_does_not_create_a_node_or_a_diagnostic(): void
    {
        $file = $this->createTempFile('barrel.ts', <<<'TS'
export { Foo as Bar } from './x';
export { Baz } from './y';
export * from './z';

export class Real {
  run(): void {}
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(['typescript:barrel.Real::run'], array_map(fn($n) => $n->id(), $result['nodes']));
        self::assertSame([], $result['diagnostics']);
        // The re-exports are only pseudo-edges for CrossLanguageEdgeDetector, not calls between nodes.
        self::assertSame(
            ['ts_reexport'],
            array_values(array_unique(array_map(fn($e) => $e->type(), $result['edges'])))
        );
    }

    public function test_heritage_clauses_of_the_project_are_recorded_for_the_detector(): void
    {
        $this->createTempFile('base.ts', "export class Base {}\nexport interface Port {}\n");
        $file = $this->createTempFile('kinds.ts', <<<'TS'
import { Base, Port } from './base';
import * as lib from './base';
import { Component } from 'react';

export interface Local<T> extends Port {
  run(item: T): void;
}

export class Box<T extends object> extends Base<T> implements Local<T>, Port {
  run(item: T): void {}
}

export class Wide
  extends lib.Base
  implements Local<string> {
  run(item: string): void {}
}

export class Mixed extends mixin(Base) {}

export class View extends Component {}
TS);

        $result = $this->makeParser()->parse($file);

        $tuples = array_values(array_map(
            fn($e) => [$e->from(), $e->to(), $e->method()],
            array_filter($result['edges'], fn($e) => $e->type() === 'ts_type')
        ));
        self::assertEqualsCanonicalizing([
            ['ts_type:kinds.Local', 'ts_type:kinds.Local', 'interface'],
            ['ts_type:kinds.Local', 'ts_type:base.Port', 'extends'],
            ['ts_type:kinds.Box', 'ts_type:base.Base', 'extends'],
            ['ts_type:kinds.Box', 'ts_type:kinds.Local', 'implements'],
            ['ts_type:kinds.Box', 'ts_type:base.Port', 'implements'],
            ['ts_type:kinds.Wide', 'ts_type:base.Base', 'extends'],
            ['ts_type:kinds.Wide', 'ts_type:kinds.Local', 'implements'],
        ], $tuples);
    }

    public function test_inherited_super_and_interface_calls_become_placeholders_for_the_hierarchy(): void
    {
        $file = $this->createTempFile('calls.ts', <<<'TS'
import { Base } from './base';

interface Port {
  send(): void;
}

export class Child extends Base {
  go(port: Port): void {
    this.inherited();
    super.go(port);
    port.send();
  }
}

export class Alone {
  go(): void {
    this.missing();
  }
}
TS);

        $result = $this->makeParser()->parse($file);

        $placeholders = array_values(array_map(
            fn($e) => [$e->from(), $e->to(), $e->line()],
            array_filter($result['edges'], fn($e) => $e->type() === 'import_call')
        ));
        self::assertSame([
            ['typescript:calls.Child::go', 'ts_import:calls.Child::inherited', 9],
            ['typescript:calls.Child::go', 'ts_import:base.Base::go', 10],
            ['typescript:calls.Child::go', 'ts_import:calls.Port::send', 11],
        ], $placeholders);
        // A class without `extends` has nothing to inherit: still an unresolved call.
        self::assertSame(['missing'], array_map(fn($c) => $c->method, $result['unresolved']));
    }

    public function test_re_exports_are_recorded_for_the_detector_to_follow(): void
    {
        $file = $this->createTempFile('barrel.ts', <<<'TS'
export { Foo as Bar, type Baz, default as Skipped } from './x';
export {
  Multi,
} from './y';
export * from './z';
export * as ns from './w';
export { External } from 'some-package';
TS);

        $result = $this->makeParser()->parse($file);

        $tuples = array_map(fn($e) => [$e->from(), $e->to(), $e->type(), $e->line()], $result['edges']);
        self::assertSame([
            ['ts_reexport:barrel::Bar', 'ts_reexport:x::Foo', 'ts_reexport', 1],
            ['ts_reexport:barrel::Baz', 'ts_reexport:x::Baz', 'ts_reexport', 1],
            ['ts_reexport:barrel::Multi', 'ts_reexport:y::Multi', 'ts_reexport', 2],
            ['ts_reexport:barrel::*', 'ts_reexport:z::*', 'ts_reexport', 5],
        ], $tuples);
    }

    public function test_satisfies_does_not_break_detection_around_it(): void
    {
        $file = $this->createTempFile('sat.ts', <<<'TS'
const config = {
  retries: 3,
  handlers: { a: () => 1 },
} satisfies Config;

export const one = (n: number) => helper(n) satisfies number;

export default {
  name: 'x',
} satisfies Plugin;

export class Svc {
  run(): void {
    helper(1);
  }
}

export function after(): void {
  helper(1);
}

function helper(n: number): number {
  return n;
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            ['typescript:sat::one', 'typescript:sat.Svc::run', 'typescript:sat::after', 'typescript:sat::helper'],
            array_map(fn($n) => $n->id(), $result['nodes'])
        );
        self::assertSame([], $result['diagnostics']);
        self::assertEqualsCanonicalizing(
            [
                ['typescript:sat::one', 'typescript:sat::helper', 'ts_call', 'resolved'],
                ['typescript:sat.Svc::run', 'typescript:sat::helper', 'ts_call', 'resolved'],
                ['typescript:sat::after', 'typescript:sat::helper', 'ts_call', 'resolved'],
            ],
            $this->edgeTuples($result)
        );
    }

    // -------------------------------------------------------------------------
    // ID segments through the codec (T30)
    // -------------------------------------------------------------------------

    public function test_ids_with_awkward_file_names_round_trip_through_the_codec(): void
    {
        $dir = $this->tempDir . '/src/100%/a~b';
        mkdir($dir, 0777, true);
        $file = $dir . '/user.service.v2.ts';
        file_put_contents($file, "export function run(): void {}\n");

        $result = $this->makeParser()->parse($file);

        $node = $result['nodes'][0];
        self::assertSame('typescript:src.100%25.a%7Eb.user%2Eservice%2Ev2::run', $node->id());
        $segments = explode('.', $node->class());
        self::assertSame(
            ['src', '100%', 'a~b', 'user.service.v2'],
            array_map(\FlowEngine\Domain\Flow\NodeIdCodec::decodeTypeScriptSegment(...), $segments)
        );
    }

    // -------------------------------------------------------------------------
    // new X() is a call to X::constructor; calls on the declaration line
    // -------------------------------------------------------------------------

    public function test_new_of_an_imported_class_is_a_constructor_call_not_a_bare_call_to_the_class(): void
    {
        $file = $this->createTempFile('src/factory.ts', <<<'TS'
import { Widget } from './models/widget';
import * as W from './models/widget';

export function make(): void {
    const w = new Widget('a');
    const x = new W.Widget('b');
    const y = new Widget<string>('c');
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [
                ['typescript:src.factory::make', 'ts_import:src.models.widget.Widget::constructor', 'import_call', 'resolved', 5],
                ['typescript:src.factory::make', 'ts_import:src.models.widget.Widget::constructor', 'import_call', 'resolved', 6],
                ['typescript:src.factory::make', 'ts_import:src.models.widget.Widget::constructor', 'import_call', 'resolved', 7],
            ],
            array_map(
                static fn($e) => [$e->from(), $e->to(), $e->type(), $e->confidence(), $e->line()],
                $result['edges']
            )
        );
    }

    public function test_new_of_a_class_of_the_same_file_links_only_a_declared_constructor(): void
    {
        $file = $this->createTempFile('same.ts', <<<'TS'
class WithCtor {
    constructor(private x: number) {}
    other(): void {}
}

class WithoutCtor {
    first(): void {}
}

export function run(): void {
    new WithCtor(1);
    new WithoutCtor();
}
TS);

        $result = $this->makeParser()->parse($file);

        self::assertSame(
            [['typescript:same::run', 'typescript:same.WithCtor::constructor', 'ts_call', 'resolved']],
            $this->edgeTuples($result)
        );
        self::assertSame([], $result['unresolved']);
    }

    public function test_calls_on_the_declaration_line_are_extracted_without_reading_the_name_as_a_call(): void
    {
        $file = $this->createTempFile('a.ts', <<<'TS'
function gamma() { return 3; }
function go() { return 1; }

export function sameLine() { gamma(); }

export class Svc {
    go() { this.helper(); gamma(); }
    helper() {}
}
TS);

        $result = $this->makeParser()->parse($file);

        $tuples = $this->edgeTuples($result);
        self::assertContains(['typescript:a::sameLine', 'typescript:a::gamma', 'ts_call', 'resolved'], $tuples);
        self::assertContains(['typescript:a.Svc::go', 'typescript:a.Svc::helper', 'ts_call', 'resolved'], $tuples);
        self::assertContains(['typescript:a.Svc::go', 'typescript:a::gamma', 'ts_call', 'resolved'], $tuples);
        // `go() {` declares the method: it is not a call to the top-level function `go`
        self::assertNotContains(['typescript:a.Svc::go', 'typescript:a::go', 'ts_call', 'resolved'], $tuples);
        self::assertCount(3, $tuples);
    }
}
