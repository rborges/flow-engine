<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Application\Policy\DefaultNodeVisibilityPolicy;
use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use FlowEngine\Infrastructure\Analyzer\FlowBuilder;
use FlowEngine\Infrastructure\Analyzer\Visitors\TypeBinding;
use PHPUnit\Framework\TestCase;

/**
 * Receiver typing honesty: a `resolved` edge is proven by the code; a convention or an
 * ambiguous type is `inferred`; what is not known is an UnresolvedCall.
 *
 * Covers inferred bindings reaching callables, closure/arrow scopes, reassignment through
 * foreach/list/catch, properties assigned with different types and anonymous classes.
 */
final class AstParserReceiverScopeTest extends TestCase
{
    private AstParser $parser;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->parser = new AstParser(new DefaultNodeFactory());
        $this->tempDir = sys_get_temp_dir() . '/flow-engine-scope-' . uniqid();
        mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tempDir . '/*.php'));
        rmdir($this->tempDir);
    }

    /**
     * @return array{pairs: array<string, string>, unresolved: string[], result: array<string, mixed>}
     */
    private function analyze(string $php): array
    {
        $file = $this->tempDir . '/' . uniqid('t_', true) . '.php';
        file_put_contents($file, $php);
        $result = $this->parser->parse($file);

        $pairs = [];
        foreach ($result['edges'] as $edge) {
            $pairs[$edge->from() . ' -> ' . $edge->to()] = $edge->confidence();
        }

        $unresolved = array_map(
            fn($c) => $c->fromNodeId . ' : ' . $c->receiver . '->' . $c->method,
            $result['unresolved']
        );

        return ['pairs' => $pairs, 'unresolved' => $unresolved, 'result' => $result];
    }

    // ------------------------------------------------ inferred bindings (callables)

    public function test_callable_on_a_codeigniter_property_is_inferred_not_resolved(): void
    {
        $r = $this->analyze('<?php
class C {
    public function __construct() { $this->load->library("mailer"); }
    public function cb() { return array_map([$this->mailer, "send"], [1]); }
    public function cbVar() { $x = $this->mailer; return array_map([$x, "send"], [1]); }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['C::cb -> Mailer::send'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['C::cbVar -> Mailer::send'] ?? null);
    }

    public function test_callable_on_a_union_parameter_is_one_inferred_edge_per_class(): void
    {
        $r = $this->analyze('<?php
namespace App;
class C {
    public function cb(Mailer|string $u, Mailer|Logger $v) {
        array_map([$u, "send"], [1]);
        array_map([$v, "run"], [1]);
    }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['App\C::cb -> App\Mailer::send'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\C::cb -> App\Mailer::run'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\C::cb -> App\Logger::run'] ?? null);
    }

    public function test_callable_on_a_typed_receiver_stays_resolved(): void
    {
        $r = $this->analyze('<?php
namespace App;
class C {
    private ?Mailer $mailer = null;
    public function cb(Logger $l) {
        array_map([$this->mailer, "send"], [1]);
        array_map([$l, "run"], [1]);
    }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\C::cb -> App\Mailer::send'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\C::cb -> App\Logger::run'] ?? null);
    }

    public function test_callable_on_a_nested_property_does_not_take_the_type_of_the_owner(): void
    {
        $r = $this->analyze('<?php
namespace App;
class C {
    private Mailer $typed;
    public function nested(Logger $l) {
        array_map([$this->typed->transport, "send"], [1]);
        array_map([$l->handler, "send"], [1]);
    }
}
');

        $this->assertArrayNotHasKey('App\C::nested -> App\Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('App\C::nested -> App\Logger::send', $r['pairs']);
    }

    public function test_method_call_through_a_chain_from_an_inferred_binding_is_not_resolved(): void
    {
        $r = $this->analyze('<?php
namespace App\Bootstrap { class Container {} }
namespace App {
class C {
    public function run(\App\Bootstrap\Container|string $c) { $c->analyze()->execute(); }
}
}
');

        $this->assertArrayNotHasKey('App\C::run -> App\Application\UseCase\Analyze::execute', $r['pairs']);
    }

    // ------------------------------------------------ closure / arrow function scopes

    public function test_closure_parameter_shadows_the_outer_typed_variable(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function closureShadow(Mailer $m, array $list): void {
        array_map(function (Logger $m) { $m->run(); }, $list);
        array_map(function ($m) { $m->send(); }, $list);
        $m->flush();
    }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::closureShadow -> App\Logger::run'] ?? null);
        $this->assertArrayNotHasKey('App\Svc::closureShadow -> App\Mailer::run', $r['pairs']);
        $this->assertArrayNotHasKey('App\Svc::closureShadow -> App\Mailer::send', $r['pairs']);
        $this->assertContains('App\Svc::closureShadow : $m->send', $r['unresolved']);
        // The outer scope is back after the closure.
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::closureShadow -> App\Mailer::flush'] ?? null);
    }

    public function test_arrow_function_parameter_shadows_the_outer_typed_variable(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function arrowShadow(Mailer $m, array $list): void {
        array_map(fn($m) => $m->send(), $list);
        array_map(fn(Logger $m) => $m->run(), $list);
        $m->flush();
    }
}
');

        $this->assertArrayNotHasKey('App\Svc::arrowShadow -> App\Mailer::send', $r['pairs']);
        $this->assertContains('App\Svc::arrowShadow : $m->send', $r['unresolved']);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::arrowShadow -> App\Logger::run'] ?? null);
        $this->assertArrayNotHasKey('App\Svc::arrowShadow -> App\Mailer::run', $r['pairs']);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::arrowShadow -> App\Mailer::flush'] ?? null);
    }

    public function test_arrow_function_inherits_the_outer_variables_it_does_not_shadow(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function inherit(Mailer $m, array $list): void {
        array_map(fn($x) => $m->send(), $list);
    }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::inherit -> App\Mailer::send'] ?? null);
    }

    public function test_closure_keeps_the_type_of_variables_imported_with_use_and_drops_the_others(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function viaUse(Mailer $m, Logger $l, array $list): void {
        array_map(function ($x) use ($m) { $m->send(); $l->run(); }, $list);
        array_map(function ($x) use (&$l) { $l->write(); }, $list);
    }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::viaUse -> App\Mailer::send'] ?? null);
        $this->assertArrayNotHasKey('App\Svc::viaUse -> App\Logger::run', $r['pairs']);
        $this->assertContains('App\Svc::viaUse : $l->run', $r['unresolved']);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::viaUse -> App\Logger::write'] ?? null);
    }

    public function test_assignment_inside_a_closure_does_not_leak_to_the_outer_scope(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function leak(Mailer $m): void {
        $f = function () { $m = new Logger(); $m->run(); };
        $m->send();
    }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::leak -> App\Logger::run'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::leak -> App\Mailer::send'] ?? null);
    }

    // ------------------------------------------------ properties with divergent types

    public function test_untyped_property_assigned_with_different_types_is_inferred_for_both(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private $handler;
    public function early(): void { $this->handler->run(); }
    public function setA(Mailer $a): void { $this->handler = $a; }
    public function setB(Logger $b): void { $this->handler = $b; }
    public function useHandler(): void { $this->handler->run(); }
}
');

        foreach (['early', 'useHandler'] as $method) {
            $this->assertSame(Edge::INFERRED, $r['pairs']["App\\Svc::$method -> App\\Mailer::run"] ?? null);
            $this->assertSame(Edge::INFERRED, $r['pairs']["App\\Svc::$method -> App\\Logger::run"] ?? null);
        }
    }

    public function test_untyped_property_assigned_with_one_type_everywhere_is_resolved(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private $handler;
    public function setA(Mailer $a): void { $this->handler = $a; }
    public function setB(): void { $this->handler = new Mailer(); }
    public function useHandler(): void { $this->handler->run(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::useHandler -> App\Mailer::run'] ?? null);
    }

    public function test_divergent_new_assignments_are_inferred_and_declared_type_wins(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private $handler;
    private Mailer $typed;
    public function a(): void { $this->handler = new Mailer(); $this->typed = new Logger(); }
    public function b(): void { $this->handler = new Logger(); }
    public function use(): void { $this->handler->run(); $this->typed->send(); }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Svc::use -> App\Mailer::run'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Svc::use -> App\Logger::run'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::use -> App\Mailer::send'] ?? null);
        $this->assertArrayNotHasKey('App\Svc::use -> App\Logger::send', $r['pairs']);
    }

    public function test_property_assigned_from_a_local_reassigned_to_another_type_is_not_resolved_to_the_parameter_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private $handler;
    public function set(Mailer $a): void { $a = new Logger(); $this->handler = $a; }
    public function use(): void { $this->handler->run(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::use -> App\Logger::run'] ?? null);
        $this->assertArrayNotHasKey('App\Svc::use -> App\Mailer::run', $r['pairs']);
    }

    // ------------------------------------------------ reassignment: foreach / list / catch

    public function test_foreach_variables_lose_the_previous_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function value(Mailer $x, array $items): void { foreach ($items as $x) { $x->send(); } }
    public function key(Mailer $k, array $items): void { foreach ($items as $k => $v) { $k->send(); } }
    public function destructure(Mailer $a, array $items): void { foreach ($items as [$a, $b]) { $a->send(); } }
}
');

        $this->assertArrayNotHasKey('App\Svc::value -> App\Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('App\Svc::key -> App\Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('App\Svc::destructure -> App\Mailer::send', $r['pairs']);
        $this->assertContains('App\Svc::value : $x->send', $r['unresolved']);
    }

    public function test_list_destructuring_loses_the_previous_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function short(Mailer $y, array $pair): void { [$y] = $pair; $y->run(); }
    public function keyed(Mailer $y, array $pair): void { ["a" => $y] = $pair; $y->run(); }
    public function long(Mailer $y, array $pair): void { list($y, $z) = $pair; $y->run(); }
    public function nested(Mailer $y, array $pair): void { [[$y]] = $pair; $y->run(); }
    public function keep(Mailer $y, array $pair): void { [$z] = $pair; $y->run(); }
}
');

        foreach (['short', 'keyed', 'long', 'nested'] as $method) {
            $this->assertArrayNotHasKey("App\\Svc::$method -> App\\Mailer::run", $r['pairs'], $method);
        }
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::keep -> App\Mailer::run'] ?? null);
    }

    public function test_catch_variable_gets_the_exception_class_when_it_is_a_single_class(): void
    {
        $r = $this->analyze('<?php
namespace App;
class FooException extends \Exception { public function context(): void {} }
class Svc {
    public function single(Mailer $e): void {
        try { $e->send(); } catch (FooException $e) { $e->context(); }
    }
    public function multi(): void {
        try { } catch (FooException | BarException $e) { $e->context(); }
    }
    public function untyped($e): void {
        try { } catch (\RuntimeException $e) { $e->getMessage(); }
    }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::single -> App\Mailer::send'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::single -> App\FooException::context'] ?? null);
        $this->assertArrayNotHasKey('App\Svc::single -> App\Mailer::context', $r['pairs']);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Svc::multi -> App\FooException::context'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Svc::multi -> App\BarException::context'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::untyped -> RuntimeException::getMessage'] ?? null);
    }

    // ------------------------------------------------ anonymous classes

    public function test_anonymous_class_does_not_wipe_the_state_of_the_enclosing_method_and_class(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private Logger $logger;
    public function anon(Mailer $q): void {
        $o = new class { public function z(Logger $q) { $q->run(); } };
        $q->send();
        $this->logger->run();
    }
    public function after(Mailer $q): void { $q->flush(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::anon -> App\Mailer::send'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::anon -> App\Logger::run'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::after -> App\Mailer::flush'] ?? null);
    }

    public function test_anonymous_class_inside_a_free_function_keeps_the_function_scope(): void
    {
        $r = $this->analyze('<?php
namespace App;
function build(Mailer $q) {
    $o = new class { public function z() {} };
    $q->send();
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['func:App\build -> App\Mailer::send'] ?? null);
    }

    // ------------------------------------------------ event dispatch uses the shared binding

    public function test_dispatched_event_follows_the_reassigned_variable(): void
    {
        $r = $this->analyze('<?php
namespace App;
class C {
    public function reassigned(Paid $p): void { $p = new BPaid(); event($p); }
    public function typed(Paid $p): void { event($p); }
    public function union(Paid|string $p): void { event($p); }
}
');

        $dispatches = [];
        foreach ($r['result']['events']['dispatches'] ?? [] as $d) {
            $dispatches[$d['from']] = $d['event'];
        }

        $this->assertSame('App\BPaid', $dispatches['App\C::reassigned'] ?? null);
        $this->assertSame('App\Paid', $dispatches['App\C::typed'] ?? null);
        $this->assertArrayNotHasKey('App\C::union', $dispatches);
    }

    // ------------------------------------------------ resolved vs inferred class

    public function test_resolved_class_is_only_a_single_class_that_is_not_inferred(): void
    {
        $this->assertSame('App\Mailer', TypeBinding::resolved('App\Mailer')->resolvedClass());
        $this->assertNull((new TypeBinding(['App\Mailer'], inferred: true))->resolvedClass());
        $this->assertNull((new TypeBinding(['App\Mailer', 'App\Logger']))->resolvedClass());
    }

    public function test_flow_builder_drops_inferred_callable_edges_to_classes_that_are_not_nodes(): void
    {
        $nodes = [
            new Node('Welcome', 'index', __FILE__, 1),
            new Node('Mailer', 'send', __FILE__, 2),
        ];
        $edges = [
            new Edge('Welcome::index', 'MAILER::send', 'send', 'via_callable', Edge::INFERRED),
            new Edge('Welcome::index', 'Email::send', 'send', 'via_callable', Edge::INFERRED),
        ];

        $flow = (new FlowBuilder(new DefaultNodeVisibilityPolicy()))->build($nodes, $edges);

        $this->assertSame(
            ['Mailer::send inferred'],
            array_map(fn(Edge $e) => $e->to() . ' ' . $e->confidence(), $flow->edges())
        );
    }
}
