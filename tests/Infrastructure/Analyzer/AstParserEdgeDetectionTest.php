<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use PHPUnit\Framework\TestCase;

final class AstParserEdgeDetectionTest extends TestCase
{
    private AstParser $parser;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->parser = new AstParser(new DefaultNodeFactory());
        $this->tempDir = sys_get_temp_dir() . '/flow-engine-test-' . uniqid();
        mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        // Limpar arquivos temporários
        array_map('unlink', glob($this->tempDir . '/*.php'));
        rmdir($this->tempDir);
    }

    public function test_detects_method_call_on_this(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Calculator {
    public function calculate() {
        return $this->sum(1, 2);
    }
    public function sum($a, $b) {
        return $a + $b;
    }
}
');

        $result = $this->parser->parse($file);

        $this->assertCount(2, $result['nodes']);
        $this->assertCount(1, $result['edges']);

        $edge = $result['edges'][0];
        $this->assertEquals('App\Calculator::calculate', $edge->from());
        $this->assertEquals('App\Calculator::sum', $edge->to());
        $this->assertEquals('sum', $edge->method());
    }

    public function test_detects_static_method_call(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class UserService {
    public function create() {
        Validator::check();
    }
}
class Validator {
    public static function check() {}
}
');

        $result = $this->parser->parse($file);

        $this->assertCount(2, $result['nodes']);
        $this->assertCount(1, $result['edges']);

        $edge = $result['edges'][0];
        $this->assertEquals('App\UserService::create', $edge->from());
        $this->assertEquals('App\Validator::check', $edge->to());
    }

    public function test_detects_static_method_call_with_use_alias(): void
    {
        $file = $this->createTempFile('<?php
namespace App;

use Vendor\Toolkit\Validator as InputValidator;

class UserService {
    public function create() {
        InputValidator::check();
    }
}
');

        $result = $this->parser->parse($file);
        $this->assertCount(1, $result['edges']);
        $this->assertEquals('Vendor\Toolkit\Validator::check', $result['edges'][0]->to());
    }

    public function test_detects_static_method_call_with_group_use_import(): void
    {
        $file = $this->createTempFile('<?php
namespace App;

use FlowEngine\AI\Prompt\{InterpretationPrompts, SystemPrompt};

class Interpreter {
    public function run(): void {
        InterpretationPrompts::cycles();
        SystemPrompt::text();
    }
}
');

        $result = $this->parser->parse($file);
        $targets = array_map(fn($e) => $e->to(), $result['edges']);

        $this->assertContains('FlowEngine\AI\Prompt\InterpretationPrompts::cycles', $targets);
        $this->assertContains('FlowEngine\AI\Prompt\SystemPrompt::text', $targets);
        $this->assertNotContains('App\InterpretationPrompts::cycles', $targets);
        $this->assertNotContains('App\SystemPrompt::text', $targets);
    }

    public function test_detects_new_instance_method_call(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Controller {
    public function handle() {
        (new Service())->execute();
    }
}
class Service {
    public function execute() {}
}
');

        $result = $this->parser->parse($file);

        $this->assertCount(2, $result['nodes']);
        // Now includes direct_instantiation edge + method call edge
        $this->assertCount(2, $result['edges']);

        $edgeTargets = array_map(fn($e) => $e->to(), $result['edges']);
        $this->assertContains('App\Service::execute', $edgeTargets);
        $this->assertContains('App\Service::__construct', $edgeTargets);

        $callEdge = array_values(array_filter($result['edges'], fn($e) => $e->to() === 'App\Service::execute'))[0];
        $this->assertEquals('App\Controller::handle', $callEdge->from());

        $instantiationEdge = array_values(array_filter($result['edges'], fn($e) => $e->type() === 'direct_instantiation'))[0];
        $this->assertEquals('App\Controller::handle', $instantiationEdge->from());
        $this->assertEquals('App\Service::__construct', $instantiationEdge->to());
    }

    public function test_detects_new_instance_method_call_with_use_alias(): void
    {
        $file = $this->createTempFile('<?php
namespace App;

use Vendor\Toolkit\Service as ExternalService;

class Controller {
    public function handle() {
        (new ExternalService())->execute();
    }
}
');

        $result = $this->parser->parse($file);
        // Now includes direct_instantiation edge + method call edge
        $this->assertCount(2, $result['edges']);

        $edgeTargets = array_map(fn($e) => $e->to(), $result['edges']);
        $this->assertContains('Vendor\Toolkit\Service::execute', $edgeTargets);
        $this->assertContains('Vendor\Toolkit\Service::__construct', $edgeTargets);

        $callEdge = array_values(array_filter($result['edges'], fn($e) => $e->to() === 'Vendor\Toolkit\Service::execute'))[0];
        $this->assertEquals('Vendor\Toolkit\Service::execute', $callEdge->to());
    }

    public function test_detects_chained_method_calls(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Builder {
    public function build() {
        return $this->step1()->step2();
    }
    public function step1() { return $this; }
    public function step2() { return $this; }
}
');

        $result = $this->parser->parse($file);

        $this->assertCount(3, $result['nodes']);

        // Deve detectar ambas as chamadas
        $this->assertGreaterThanOrEqual(2, count($result['edges']));

        $edgeIds = array_map(fn($e) => $e->to(), $result['edges']);
        $this->assertContains('App\Builder::step1', $edgeIds);
        $this->assertContains('App\Builder::step2', $edgeIds);
    }

    public function test_detects_method_reference_passed_as_callable_array(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Mapper {
    public function map(array $items): array {
        return array_map([$this, "normalize"], $items);
    }
    private function normalize(string $item): string {
        return trim($item);
    }
}
');

        $result = $this->parser->parse($file);

        $edgeTargets = array_map(fn($e) => $e->to(), $result['edges']);
        $this->assertContains('App\Mapper::normalize', $edgeTargets);

        $callbackEdge = array_values(array_filter(
            $result['edges'],
            fn($edge) => $edge->to() === 'App\Mapper::normalize'
        ))[0];

        $this->assertEquals('App\Mapper::map', $callbackEdge->from());
        $this->assertEquals('via_callable', $callbackEdge->type());
    }

    public function test_detects_closure_from_callable_method_reference(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Mapper {
    public function callback(): \Closure {
        return \Closure::fromCallable([$this, "normalize"]);
    }
    private function normalize(string $item): string {
        return trim($item);
    }
}
');

        $result = $this->parser->parse($file);

        $callbackEdge = array_values(array_filter(
            $result['edges'],
            fn($edge) => $edge->to() === 'App\Mapper::normalize'
        ))[0] ?? null;

        $this->assertNotNull($callbackEdge);
        $this->assertEquals('App\Mapper::callback', $callbackEdge->from());
        $this->assertEquals('via_callable', $callbackEdge->type());
    }

    public function test_detects_callable_array_with_inferable_variable_class(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Controller {
    public function handle(array $items): array {
        $mapper = new Mapper();
        return array_map([$mapper, "normalize"], $items);
    }
}
class Mapper {
    public function normalize(string $item): string {
        return trim($item);
    }
}
');

        $result = $this->parser->parse($file);

        $callbackEdge = array_values(array_filter(
            $result['edges'],
            fn($edge) => $edge->to() === 'App\Mapper::normalize'
        ))[0] ?? null;

        $this->assertNotNull($callbackEdge);
        $this->assertEquals('App\Controller::handle', $callbackEdge->from());
        $this->assertEquals('via_callable', $callbackEdge->type());
    }

    /**
     * @return array<int, array{from: string, to: string, type: string}>
     */
    private function callableEdges(string $code): array
    {
        $result = $this->parser->parse($this->createTempFile($code));

        return array_values(array_map(
            fn($e) => ['from' => $e->from(), 'to' => $e->to(), 'type' => $e->type()],
            array_filter($result['edges'], fn($e) => $e->type() === 'via_callable')
        ));
    }

    public function test_callable_callback_in_free_function_generates_edge(): void
    {
        $edges = $this->callableEdges('<?php
namespace App;
class A { public static function inner($x) { return $x; } }
function free($xs) { return array_map([A::class, "inner"], $xs); }
');

        $this->assertCount(1, $edges);
        $this->assertSame('App\A::inner', $edges[0]['to']);
        $this->assertStringStartsWith('func:', $edges[0]['from']);
    }

    public function test_callable_callback_at_file_top_level_generates_edge(): void
    {
        $edges = $this->callableEdges('<?php
namespace App;
spl_autoload_register([Loader::class, "load"]);
');

        $this->assertCount(1, $edges);
        $this->assertSame('App\Loader::load', $edges[0]['to']);
        $this->assertStringStartsWith('file:', $edges[0]['from']);
    }

    public function test_callable_string_class_is_fully_qualified_and_ignores_namespace(): void
    {
        $edges = $this->callableEdges('<?php
namespace App;
class Runner {
    public function go() {
        call_user_func("Helper::run");
        call_user_func(["Helper", "other"]);
        call_user_func(["\\\\Lib\\\\Tool", "x"]);
    }
}
');

        $targets = array_column($edges, 'to');
        $this->assertContains('Helper::run', $targets);
        $this->assertContains('Helper::other', $targets);
        $this->assertContains('Lib\Tool::x', $targets);
        $this->assertNotContains('App\Helper::run', $targets);
        $this->assertNotContains('App\Helper::other', $targets);
    }

    public function test_callable_callback_is_last_argument_for_u_variants(): void
    {
        $edges = $this->callableEdges('<?php
namespace App;
class Cmp {
    public function go($a, $b, $c) {
        array_udiff($a, $b, $c, [$this, "cmp"]);
        array_diff_ukey($a, $b, [$this, "keyCmp"]);
    }
}
');

        $targets = array_column($edges, 'to');
        $this->assertContains('App\Cmp::cmp', $targets);
        $this->assertContains('App\Cmp::keyCmp', $targets);
    }

    public function test_callable_method_name_with_scope_operator_never_produces_double_colon_id(): void
    {
        $edges = $this->callableEdges('<?php
namespace App;
class Base { }
class Child extends Base {
    public function go($xs) {
        array_map([$this, "parent::inner"], $xs);
    }
}
class Orphan {
    public function go($xs) {
        array_map([$this, "parent::inner"], $xs);
    }
}
');

        foreach ($edges as $edge) {
            $this->assertSame(1, substr_count($edge['to'], '::'), $edge['to']);
        }
        $this->assertSame(['App\Base::inner'], array_column($edges, 'to'));
    }

    public function test_handles_file_without_method_calls(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Simple {
    public function getValue() {
        return 42;
    }
}
');

        $result = $this->parser->parse($file);

        $this->assertCount(1, $result['nodes']);
        $this->assertCount(0, $result['edges']); // sem edges
    }

    public function test_ignores_dynamic_method_calls(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Dynamic {
    public function call($method) {
        return $this->$method(); // método dinâmico - ignorar
    }
}
');

        $result = $this->parser->parse($file);

        $this->assertCount(1, $result['nodes']);
        $this->assertCount(0, $result['edges']); // ignorado
    }

    public function test_multiple_calls_in_same_method(): void
    {
        $file = $this->createTempFile('<?php
namespace App;
class Workflow {
    public function execute() {
        $this->stepA();
        $this->stepB();
        $this->stepC();
    }
    public function stepA() {}
    public function stepB() {}
    public function stepC() {}
}
');

        $result = $this->parser->parse($file);

        $this->assertCount(4, $result['nodes']);
        $this->assertCount(3, $result['edges']); // 3 chamadas

        foreach ($result['edges'] as $edge) {
            $this->assertEquals('App\Workflow::execute', $edge->from());
        }
    }

    public function test_detects_fluent_container_use_case_dispatch_execute_call(): void
    {
        $file = $this->createTempFile('<?php
namespace App;

use FlowEngine\Bootstrap\Container;

class BugsCommand {
    public function handle(string $projectPath): void {
        $container = new Container($projectPath);
        $container->analyzeBugs()->execute(0, "");
    }
}
');

        $result = $this->parser->parse($file);

        $edgeTargets = array_map(fn($e) => $e->to(), $result['edges']);

        $this->assertContains('FlowEngine\Bootstrap\Container::analyzeBugs', $edgeTargets);
        $this->assertContains('FlowEngine\Application\UseCase\AnalyzeBugs::execute', $edgeTargets);
    }

    private const UNRESOLVED_FIXTURE = '<?php
namespace App;
class Mailer { public function send(): void {} }
class Job {
    private $mailer;
    public function handle(Mailer $m): void { $m->send(); }
    public function notify(): void { $this->mailer->send(); }
    public function dynamic($o, $n): void { $o->$n(); }
    public function send(): void {}
}
class Svc {
    private Mailer $mailer;
    public function run(): void { $this->mailer->send(); }
}
';

    public function test_untyped_receivers_do_not_invent_same_class_edges(): void
    {
        $result = $this->parser->parse($this->createTempFile(self::UNRESOLVED_FIXTURE));

        $pairs = array_map(fn($e) => $e->from() . ' -> ' . $e->to(), $result['edges']);

        $this->assertNotContains('App\Job::notify -> App\Job::send', $pairs);
        $this->assertNotContains('App\Svc::run -> App\Svc::send', $pairs);
        $this->assertNotContains('App\Job::handle -> App\Job::send', $pairs);
    }

    public function test_untyped_receivers_are_recorded_as_unresolved_calls(): void
    {
        $result = $this->parser->parse($this->createTempFile(self::UNRESOLVED_FIXTURE));

        $byOrigin = [];
        foreach ($result['unresolved'] as $call) {
            $byOrigin[$call->fromNodeId][] = $call;
        }

        // Propriedade tipada so por declaracao (sem __construct) ainda nao e tipada
        // pelo analisador: vira chamada nao resolvida em vez de aresta inventada.
        $this->assertSame('$this->mailer', $byOrigin['App\Svc::run'][0]->receiver);

        $handle = $byOrigin['App\Job::handle'][0];
        $this->assertSame('send', $handle->method);
        $this->assertSame('$m', $handle->receiver);
        $this->assertSame('php', $handle->language);
        $this->assertSame(6, $handle->line);

        $notify = $byOrigin['App\Job::notify'][0];
        $this->assertSame('send', $notify->method);
        $this->assertSame('$this->mailer', $notify->receiver);

        $dynamic = $byOrigin['App\Job::dynamic'][0];
        $this->assertNull($dynamic->method);
        $this->assertSame('$o', $dynamic->receiver);
    }

    public function test_constructor_typed_property_still_resolves_to_an_edge(): void
    {
        $result = $this->parser->parse($this->createTempFile('<?php
namespace App;
class Mailer { public function send(): void {} }
class Svc {
    public function __construct(private Mailer $mailer) {}
    public function run(): void { $this->mailer->send(); }
}
'));

        $pairs = array_map(fn($e) => $e->from() . ' -> ' . $e->to(), $result['edges']);

        $this->assertContains('App\Svc::run -> App\Mailer::send', $pairs);
        $this->assertSame([], $result['unresolved']);
    }

    public function test_chain_through_non_fluent_method_is_unresolved_not_invented(): void
    {
        $result = $this->parser->parse($this->createTempFile('<?php
namespace App;
class Svc {
    private $loose;
    public function run(): void { $this->repo()->save(); }
    public function repo() { return $this->loose; }
    public function save(): void {}
}
'));

        $pairs = array_map(fn($e) => $e->from() . ' -> ' . $e->to(), $result['edges']);

        $this->assertNotContains('App\Svc::run -> App\Svc::save', $pairs);
        $this->assertContains('App\Svc::run -> App\Svc::repo', $pairs);

        $unresolved = array_values(array_filter($result['unresolved'], fn($c) => $c->method === 'save'));
        $this->assertCount(1, $unresolved);
        $this->assertSame('$this->repo()', $unresolved[0]->receiver);
    }

    public function test_chain_through_self_typed_fluent_method_resolves(): void
    {
        $result = $this->parser->parse($this->createTempFile('<?php
namespace App;
class Svc {
    public function run(): void { $this->with()->save(); }
    public function with(): static { return clone $this; }
    public function save(): void {}
}
'));

        $pairs = array_map(fn($e) => $e->from() . ' -> ' . $e->to(), $result['edges']);

        $this->assertContains('App\Svc::run -> App\Svc::save', $pairs);
    }

    private function createTempFile(string $content): string
    {
        $file = $this->tempDir . '/' . uniqid('test_', true) . '.php';
        file_put_contents($file, $content);
        return $file;
    }
}
