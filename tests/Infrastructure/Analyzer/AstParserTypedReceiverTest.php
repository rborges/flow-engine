<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Application\Policy\DefaultNodeVisibilityPolicy;
use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use FlowEngine\Infrastructure\Analyzer\FlowBuilder;
use PHPUnit\Framework\TestCase;

/**
 * T49/T50/T52 (SPEC-PRECISAO-CHAMADORES RF5): receptor tipado por parametro de qualquer
 * metodo, por propriedade tipada, por atribuicao e por convencao CodeIgniter.
 */
final class AstParserTypedReceiverTest extends TestCase
{
    private AstParser $parser;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->parser = new AstParser(new DefaultNodeFactory());
        $this->tempDir = sys_get_temp_dir() . '/flow-engine-typed-' . uniqid();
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

    // ---------------------------------------------------------------- T49

    public function test_parameter_of_any_method_types_the_variable(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Mailer { public function send(): void {} }
class Job {
    public function handle(Mailer $m): void { $m->send(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Job::handle -> App\Mailer::send'] ?? null);
        $this->assertSame([], $r['unresolved']);
    }

    public function test_nullable_parameter_is_resolved(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Job {
    public function handle(?Mailer $m, Mailer|null $n): void { $m->send(); $n->send(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Job::handle -> App\Mailer::send'] ?? null);
    }

    public function test_parameter_type_does_not_leak_into_the_next_method(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Mailer { public function send(): void {} }
class Job {
    public function first(Mailer $m): void { $m->send(); }
    public function second(): void { $m->send(); }
    public function third($m): void { $m->send(); }
}
');

        $this->assertArrayHasKey('App\Job::first -> App\Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('App\Job::second -> App\Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('App\Job::third -> App\Mailer::send', $r['pairs']);
        $this->assertContains('App\Job::second : $m->send', $r['unresolved']);
        $this->assertContains('App\Job::third : $m->send', $r['unresolved']);
    }

    public function test_reassigned_parameter_loses_its_type_after_the_assignment(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Job {
    public function handle(Mailer $m, $other): void {
        $m->send();
        $m = $other;
        $m->flush();
    }
    public function chain(Mailer $m): void { $m = $m->next(); $m->flush(); }
}
');

        $this->assertArrayHasKey('App\Job::handle -> App\Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('App\Job::handle -> App\Mailer::flush', $r['pairs']);
        $this->assertContains('App\Job::handle : $m->flush', $r['unresolved']);

        // The right-hand side still sees the old type; the variable does not afterwards.
        $this->assertArrayHasKey('App\Job::chain -> App\Mailer::next', $r['pairs']);
        $this->assertArrayNotHasKey('App\Job::chain -> App\Mailer::flush', $r['pairs']);
    }

    public function test_variable_assigned_from_a_typed_parameter_inherits_the_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Job {
    public function handle(Mailer $m): void { $copy = $m; $copy->send(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Job::handle -> App\Mailer::send'] ?? null);
    }

    public function test_union_parameter_emits_one_inferred_edge_per_class(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Job {
    public function handle(Mailer|Logger $x, Cache&Store $y, int|Queue $z, int|string $n): void {
        $x->send();
        $y->clear();
        $z->push();
        $n->nothing();
    }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Job::handle -> App\Mailer::send'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Job::handle -> App\Logger::send'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Job::handle -> App\Cache::clear'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Job::handle -> App\Store::clear'] ?? null);
        // A class mixed with a builtin is not certain either.
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Job::handle -> App\Queue::push'] ?? null);
        // Only builtin types: nothing to link, and the call stays unresolved.
        $this->assertContains('App\Job::handle : $n->nothing', $r['unresolved']);
    }

    public function test_builtin_and_unknown_types_are_ignored(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Job {
    public function handle(string $s, array $a, callable $c, mixed $m, iterable $i): void {
        $s->x(); $a->x(); $c->x(); $m->x(); $i->x();
    }
}
');

        $this->assertSame([], $r['pairs']);
        $this->assertCount(5, $r['unresolved']);
    }

    public function test_self_and_parent_parameters_resolve_to_the_class_hierarchy(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Base { public function helper(): void {} }
class Child extends Base {
    public function merge(self $other, parent $base): void { $other->helper(); $base->helper(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Child::merge -> App\Child::helper'] ?? null);
        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Child::merge -> App\Base::helper'] ?? null);
    }

    public function test_fully_qualified_and_imported_parameter_types(): void
    {
        $r = $this->analyze('<?php
namespace App\Jobs;
use Lib\Mail\Mailer as PostOffice;
class Job {
    public function handle(PostOffice $a, \Other\Logger $b): void { $a->send(); $b->write(); }
}
');

        $this->assertArrayHasKey('App\Jobs\Job::handle -> Lib\Mail\Mailer::send', $r['pairs']);
        $this->assertArrayHasKey('App\Jobs\Job::handle -> Other\Logger::write', $r['pairs']);
    }

    public function test_free_function_parameter_types_the_variable_and_does_not_leak(): void
    {
        $r = $this->analyze('<?php
namespace App;
function notify(Mailer $m) { $m->send(); }
function other() { $m->send(); }
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['func:App\notify -> App\Mailer::send'] ?? null);
        $this->assertArrayNotHasKey('func:App\other -> App\Mailer::send', $r['pairs']);
    }

    public function test_property_of_another_object_does_not_take_the_type_of_that_object(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Job {
    public function handle(Request $r): void { $r->user->save(); $this->a->b->save(); }
}
');

        $this->assertArrayNotHasKey('App\Job::handle -> App\Request::save', $r['pairs']);
        $this->assertArrayNotHasKey('App\Job::handle -> App\Job::save', $r['pairs']);
    }

    public function test_non_promoted_constructor_parameter_is_not_a_property_without_assignment(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private $mailer;
    public function __construct(Mailer $mailer) {}
    public function run(): void { $this->mailer->send(); }
}
');

        $this->assertArrayNotHasKey('App\Svc::run -> App\Mailer::send', $r['pairs']);
        $this->assertContains('App\Svc::run : $this->mailer->send', $r['unresolved']);
    }

    // ---------------------------------------------------------------- T50

    public function test_typed_property_types_this_property_even_when_declared_after_the_method(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function run(): void { $this->mailer->send(); $this->maybe->send(); $this->log->write(); }
    private Mailer $mailer;
    private ?Mailer $maybe = null;
    protected Logger|Stderr $log;
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::run -> App\Mailer::send'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Svc::run -> App\Logger::write'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['App\Svc::run -> App\Stderr::write'] ?? null);
    }

    public function test_promoted_property_declared_after_use_in_class_body_order(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    public function run(): void { $this->mailer->send(); }
    public function __construct(private Mailer $mailer) {}
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::run -> App\Mailer::send'] ?? null);
    }

    public function test_property_types_do_not_leak_between_classes(): void
    {
        $r = $this->analyze('<?php
namespace App;
class A { private Mailer $mailer; }
class B { public function run(): void { $this->mailer->send(); } }
');

        $this->assertArrayNotHasKey('App\B::run -> App\Mailer::send', $r['pairs']);
        $this->assertContains('App\B::run : $this->mailer->send', $r['unresolved']);
    }

    public function test_property_assigned_from_another_typed_property_inherits_its_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private Mailer $a;
    private $b;
    public function __construct() { $this->b = $this->a; }
    public function run(): void { $this->b->send(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::run -> App\Mailer::send'] ?? null);
    }

    public function test_property_assigned_from_a_typed_parameter_inherits_its_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private $mailer;
    public function __construct(Mailer $mailer) { $this->mailer = $mailer; }
    public function run(): void { $this->mailer->send(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['App\Svc::run -> App\Mailer::send'] ?? null);
    }

    public function test_assignment_from_an_untyped_source_does_not_invent_a_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private $b;
    public function __construct($x) { $this->b = $x; }
    public function run(): void { $this->b->send(); }
}
');

        $this->assertSame([], array_filter($r['pairs'], fn($c, $k) => str_ends_with($k, '::send'), ARRAY_FILTER_USE_BOTH));
        $this->assertContains('App\Svc::run : $this->b->send', $r['unresolved']);
    }

    public function test_declared_property_type_wins_over_a_later_assignment_from_another_type(): void
    {
        $r = $this->analyze('<?php
namespace App;
class Svc {
    private Mailer $mailer;
    public function set(Other $o): void { $this->mailer = $o; }
    public function run(): void { $this->mailer->send(); }
}
');

        $this->assertArrayHasKey('App\Svc::run -> App\Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('App\Svc::run -> App\Other::send', $r['pairs']);
    }

    // ---------------------------------------------------------------- T52

    public function test_codeigniter_library_types_the_property_with_inferred_confidence(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function __construct() {
        parent::__construct();
        $this->load->library("mailer");
        $this->load->library("Report_builder");
        $this->load->library("sub/dir/pdf");
    }
    public function index() {
        $this->mailer->send();
        $this->report_builder->run();
        $this->pdf->render();
    }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> Mailer::send'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> Report_builder::run'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> Pdf::render'] ?? null);
    }

    public function test_codeigniter_library_alias_is_the_third_argument(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function index() {
        $this->load->library("mailer", null, "post");
        $this->post->send();
        $this->mailer->send();
    }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> Mailer::send'] ?? null);
        // Only one edge: `$this->mailer` no longer exists once an alias was given.
        $this->assertCount(1, array_filter($r['pairs'], fn($c, $k) => str_ends_with($k, 'Mailer::send'), ARRAY_FILTER_USE_BOTH));
        $this->assertContains('Welcome::index : $this->mailer->send', $r['unresolved']);
    }

    public function test_codeigniter_library_array_form_types_each_property(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function index() {
        $this->load->library(["mailer", "pdf"]);
        $this->mailer->send();
        $this->pdf->render();
    }
}
');

        $this->assertArrayHasKey('Welcome::index -> Mailer::send', $r['pairs']);
        $this->assertArrayHasKey('Welcome::index -> Pdf::render', $r['pairs']);
    }

    public function test_codeigniter_model_uses_the_name_as_given_and_the_second_argument_as_alias(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function index() {
        $this->load->model("user_model");
        $this->load->model("admin/order_model", "orders");
        $this->user_model->find();
        $this->orders->all();
    }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> User_model::find'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> Order_model::all'] ?? null);
    }

    public function test_codeigniter_loader_calls_are_not_recorded_as_unresolved_and_dynamic_names_are_ignored(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function index($name) {
        $this->load->library("mailer");
        $this->load->library($name);
        $this->load->view("home");
        $this->mailer->send();
    }
}
');

        $this->assertSame(['Welcome::index : $this->load->view'], $r['unresolved']);
    }

    public function test_load_on_something_other_than_this_load_is_not_a_codeigniter_loader(): void
    {
        $r = $this->analyze('<?php
class Welcome {
    public function index($loader) {
        $loader->library("mailer");
        $this->mailer->send();
    }
}
');

        $this->assertArrayNotHasKey('Welcome::index -> Mailer::send', $r['pairs']);
    }

    public function test_codeigniter_load_in_a_method_declared_after_the_use_still_types_the_property(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function index() {
        $this->mailer->send();
        $this->user_model->find(1);
    }
    public function __construct() {
        $this->load->library("/mailer.php");
        $this->load->model("admin/user_model");
    }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> Mailer::send'] ?? null);
        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::index -> User_model::find'] ?? null);
    }

    public function test_codeigniter_list_form_maps_name_to_alias_for_library_and_model(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function index() {
        $this->load->library(["cart", "mailer" => "mail"]);
        $this->load->model(["user_model", "order_model" => "orders"]);
        $this->cart->total();
        $this->mail->send();
        $this->user_model->find(1);
        $this->orders->all();
    }
}
');

        $this->assertArrayHasKey('Welcome::index -> Cart::total', $r['pairs']);
        $this->assertArrayHasKey('Welcome::index -> Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('Welcome::index -> Mail::send', $r['pairs']);
        $this->assertArrayHasKey('Welcome::index -> User_model::find', $r['pairs']);
        $this->assertArrayHasKey('Welcome::index -> Order_model::all', $r['pairs']);
    }

    public function test_codeigniter_property_copied_into_another_property_in_any_order(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function notify() {
        $this->last->send();
    }
    public function __construct() {
        $this->last = $this->channel;
        $this->channel = $this->mailer;
        $this->load->library("mailer");
    }
}
');

        $this->assertSame(Edge::INFERRED, $r['pairs']['Welcome::notify -> Mailer::send'] ?? null);
    }

    public function test_codeigniter_loader_does_not_override_a_declared_property_type_nor_leak_to_the_next_class(): void
    {
        $r = $this->analyze('<?php
class Welcome extends CI_Controller {
    public function __construct(private Notifier $mailer) {
        $this->load->library("mailer");
    }
    public function index() {
        $this->mailer->send();
    }
}
class Other {
    public function run() { $this->mailer->send(); }
}
');

        $this->assertSame(Edge::RESOLVED, $r['pairs']['Welcome::index -> Notifier::send'] ?? null);
        $this->assertArrayNotHasKey('Welcome::index -> Mailer::send', $r['pairs']);
        $this->assertArrayNotHasKey('Other::run -> Mailer::send', $r['pairs']);
    }

    // ------------------------------------------------- FlowBuilder (alvo inferred)

    public function test_flow_builder_keeps_inferred_method_edges_only_when_the_target_exists(): void
    {
        $nodes = [
            new Node('Welcome', 'index', __FILE__, 1),
            new Node('Payment_gateway', 'charge', __FILE__, 2),
            new Node('App\Mailer', 'send', __FILE__, 3),
        ];
        $edges = [
            // Convention is case-insensitive: library('payment_gateway') vs class Payment_Gateway.
            new Edge('Welcome::index', 'PAYMENT_GATEWAY::charge', 'charge', 'method_call', Edge::INFERRED),
            // No such class in the project (CI_Email, vendor): dropped.
            new Edge('Welcome::index', 'Email::send', 'send', 'method_call', Edge::INFERRED),
            // Exact target kept as is.
            new Edge('Welcome::index', 'App\Mailer::send', 'send', 'method_call', Edge::INFERRED),
            // Resolved edges are never touched, even to unknown targets (vendor classes).
            new Edge('Welcome::index', 'Vendor\Lib::run', 'run', 'method_call'),
        ];

        $flow = (new FlowBuilder(new DefaultNodeVisibilityPolicy()))->build($nodes, $edges);

        $targets = array_map(fn(Edge $e) => $e->to() . ' ' . $e->confidence(), $flow->edges());
        sort($targets);

        $this->assertSame([
            'App\Mailer::send inferred',
            'Payment_gateway::charge inferred',
            'Vendor\Lib::run resolved',
        ], $targets);
    }
}
