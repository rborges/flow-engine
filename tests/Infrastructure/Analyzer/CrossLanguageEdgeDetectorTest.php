<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\CrossLanguageEdgeDetector;
use PHPUnit\Framework\TestCase;

final class CrossLanguageEdgeDetectorTest extends TestCase
{
    private string $tempDir;
    private DefaultNodeFactory $factory;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/cled-test-' . uniqid();
        mkdir($this->tempDir, 0777, true);
        $this->factory = new DefaultNodeFactory();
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

    private function createTempFile(string $name): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, '<?php // stub');
        return $path;
    }

    private function makeNode(string $class, string $method, string $language, ?array $metadata = null): Node
    {
        $file = $this->createTempFile(uniqid('node_', true) . '.php');
        return $this->factory->create($class, $method, $file, 1, $language, $metadata);
    }

    // -------------------------------------------------------------------------

    public function test_resolves_fetch_url_to_php_node_with_matching_http_path(): void
    {
        $phpNode = $this->makeNode(
            'App\\Controller\\UserController',
            'index',
            'php',
            ['http_method' => 'GET', 'http_path' => '/api/users']
        );

        $tsNode = $this->makeNode('src.services.UserService', 'loadUsers', 'typescript');

        $virtualEdge = new Edge($tsNode->id(), 'http:GET:/api/users', 'fetch', 'http_call');

        $detector = new CrossLanguageEdgeDetector();
        $result   = $detector->detect([$phpNode, $tsNode], [$virtualEdge]);

        // Should have original + resolved edge
        self::assertCount(2, $result);

        $resolvedEdge = null;
        foreach ($result as $edge) {
            if ($edge->to() === $phpNode->id()) {
                $resolvedEdge = $edge;
            }
        }

        self::assertNotNull($resolvedEdge, 'Resolved edge to PHP node not found');
        self::assertSame($tsNode->id(), $resolvedEdge->from());
        self::assertSame('http_call', $resolvedEdge->type());
    }

    public function test_no_match_when_paths_differ(): void
    {
        $phpNode = $this->makeNode(
            'App\\Controller\\OrderController',
            'list',
            'php',
            ['http_method' => 'GET', 'http_path' => '/api/orders']
        );

        $tsNode = $this->makeNode('src.client.ApiClient', 'getUsers', 'typescript');

        $virtualEdge = new Edge($tsNode->id(), 'http:GET:/api/users', 'fetch', 'http_call');

        $detector = new CrossLanguageEdgeDetector();
        $result   = $detector->detect([$phpNode, $tsNode], [$virtualEdge]);

        // No match — result should be identical to input
        self::assertCount(1, $result);
        self::assertSame('http:GET:/api/users', $result[0]->to());
    }

    public function test_matches_with_path_parameter(): void
    {
        $phpNode = $this->makeNode(
            'App\\Controller\\UserController',
            'show',
            'php',
            ['http_method' => 'GET', 'http_path' => '/api/users/{id}']
        );

        $tsNode = $this->makeNode('src.services.UserService', 'getUserById', 'typescript');

        // The TS client calls a concrete URL — should match the parameterised route
        $virtualEdge = new Edge($tsNode->id(), 'http:GET:/api/users/123', 'fetch', 'http_call');

        $detector = new CrossLanguageEdgeDetector();
        $result   = $detector->detect([$phpNode, $tsNode], [$virtualEdge]);

        self::assertCount(2, $result);

        $resolvedEdge = null;
        foreach ($result as $edge) {
            if ($edge->to() === $phpNode->id()) {
                $resolvedEdge = $edge;
            }
        }

        self::assertNotNull($resolvedEdge, 'Resolved edge not found for parameterised route');
    }

    public function test_returns_both_virtual_and_resolved_edges(): void
    {
        $phpNode = $this->makeNode(
            'App\\Controller\\ProductController',
            'index',
            'php',
            ['http_method' => 'GET', 'http_path' => '/api/products']
        );

        $tsNode = $this->makeNode('src.api.ProductApi', 'fetchProducts', 'typescript');

        $virtualEdge = new Edge($tsNode->id(), 'http:GET:/api/products', 'fetch', 'http_call');

        $detector = new CrossLanguageEdgeDetector();
        $result   = $detector->detect([$phpNode, $tsNode], [$virtualEdge]);

        self::assertCount(2, $result, 'Should have both the virtual edge and the resolved real edge');

        $tos = array_map(fn($e) => $e->to(), $result);
        self::assertContains('http:GET:/api/products', $tos, 'Virtual edge should be kept');
        self::assertContains($phpNode->id(), $tos, 'Resolved real edge should be added');
    }

    // ── TypeScript import resolution ─────────────────────────────────────────

    public function test_resolves_ts_import_virtual_edge_for_function_export(): void
    {
        // Target: an exported function in another TS module
        $targetNode = $this->makeNode('src.shared.lib.api-client', 'getMetrics', 'typescript');
        $callerNode = $this->makeNode('src.app.page', 'Page', 'typescript');

        $virtualEdge = new Edge(
            $callerNode->id(),
            'ts_import:src.shared.lib.api-client::getMetrics',
            'getMetrics',
            'import_call'
        );

        $detector = new CrossLanguageEdgeDetector();
        $result   = $detector->detect([$targetNode, $callerNode], [$virtualEdge]);

        // The placeholder is replaced by the real edge (no edge to an id that is not a node)
        self::assertCount(1, $result);

        $resolvedEdge = null;
        foreach ($result as $edge) {
            if ($edge->to() === $targetNode->id()) {
                $resolvedEdge = $edge;
            }
        }

        self::assertNotNull($resolvedEdge, 'Resolved edge to target function node not found');
        self::assertSame($callerNode->id(), $resolvedEdge->from());
        self::assertSame('import_call', $resolvedEdge->type());
        self::assertFalse($resolvedEdge->isInferred());
    }

    public function test_class_placeholder_never_links_to_an_arbitrary_first_method(): void
    {
        // The old `{module}::{Class}` placeholder (a bare `Widget()` call) used to link to the first
        // method of the class: an arbitrary target. It must now match nothing.
        $classMethodNode = $this->makeNode('src.services.UserService', 'getUser', 'typescript');
        $callerNode      = $this->makeNode('src.app.page', 'Page', 'typescript');

        $virtualEdge = new Edge(
            $callerNode->id(),
            'ts_import:src.services::UserService',
            'UserService',
            'import_call'
        );

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved([$classMethodNode, $callerNode], [$virtualEdge]);

        self::assertSame([], $result['edges']);
        self::assertCount(1, $result['unresolved']);
    }

    public function test_new_of_a_class_resolves_to_its_declared_constructor(): void
    {
        $constructor = $this->makeNode('src.models.Widget', 'constructor', 'typescript');
        $first       = $this->makeNode('src.models.Widget', 'helper', 'typescript');
        $caller      = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$first, $constructor, $caller],
            [new Edge($caller->id(), 'ts_import:src.models.Widget::constructor', 'constructor', 'import_call', Edge::RESOLVED, 4)]
        );

        self::assertCount(1, $result['edges']);
        self::assertSame($constructor->id(), $result['edges'][0]->to());
        self::assertFalse($result['edges'][0]->isInferred());
        self::assertSame([], $result['unresolved']);
    }

    public function test_new_of_a_class_without_constructor_leaves_neither_edge_nor_unresolved_call(): void
    {
        $method = $this->makeNode('src.models.NoCtor', 'first', 'typescript');
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$method, $caller],
            [new Edge($caller->id(), 'ts_import:src.models.NoCtor::constructor', 'constructor', 'import_call', Edge::RESOLVED, 4)]
        );

        self::assertSame([], $result['edges']);
        self::assertSame([], $result['unresolved']);
    }

    public function test_resolves_ts_import_of_a_specific_class_method_as_resolved(): void
    {
        $first  = $this->makeNode('src.services.UserService', 'getUser', 'typescript');
        $second = $this->makeNode('src.services.UserService', 'saveUser', 'typescript');
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detect(
            [$first, $second, $caller],
            [new Edge($caller->id(), 'ts_import:src.services.UserService::saveUser', 'saveUser', 'import_call')]
        );

        self::assertCount(1, $result);
        self::assertSame($second->id(), $result[0]->to());
        self::assertFalse($result[0]->isInferred());
    }

    public function test_dropped_import_placeholder_becomes_an_unresolved_call_with_its_line(): void
    {
        $callerNode  = $this->makeNode('src.app.page', 'Page', 'typescript');
        $virtualEdge = new Edge(
            $callerNode->id(),
            'ts_import:src.svc.Svc::inherited',
            'inherited',
            'import_call',
            Edge::RESOLVED,
            17
        );

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved([$callerNode], [$virtualEdge]);

        // The target is not a node: no edge at all, not an edge to a made-up id ...
        self::assertSame([], $result['edges']);
        // ... but the call is not lost without a trace.
        self::assertCount(1, $result['unresolved']);
        $call = $result['unresolved'][0];
        self::assertSame($callerNode->id(), $call->fromNodeId);
        self::assertSame('inherited', $call->method);
        self::assertSame($callerNode->file(), $call->file);
        self::assertSame(17, $call->line);
        self::assertSame('src.svc.Svc', $call->receiver);
        self::assertSame('typescript', $call->language);
    }

    public function test_unresolved_receiver_is_the_readable_module_path_not_the_encoded_one(): void
    {
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$caller],
            [new Edge($caller->id(), 'ts_import:src.user%2Eservice.UserService::missing', 'missing', 'import_call', Edge::RESOLVED, 2)]
        );

        self::assertSame('src.user.service.UserService', $result['unresolved'][0]->receiver);
    }

    public function test_directory_import_reaches_declarations_made_in_its_index_file(): void
    {
        $util   = $this->makeNode('src.sub.index', 'util', 'typescript');
        $method = $this->makeNode('src.sub.index.Direct', 'hi', 'typescript');
        $ctor   = $this->makeNode('src.sub.index.Direct', 'constructor', 'typescript');
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$util, $method, $ctor, $caller],
            [
                new Edge($caller->id(), 'ts_import:src.sub::util', 'util', 'import_call', Edge::RESOLVED, 3),
                new Edge($caller->id(), 'ts_import:src.sub.Direct::hi', 'hi', 'import_call', Edge::RESOLVED, 4),
                new Edge($caller->id(), 'ts_import:src.sub.Direct::constructor', 'constructor', 'import_call', Edge::RESOLVED, 5),
            ]
        );

        self::assertEqualsCanonicalizing([$util->id(), $method->id(), $ctor->id()], array_map(fn(Edge $e) => $e->to(), $result['edges']));
        self::assertSame([], $result['unresolved']);
    }

    public function test_a_sibling_file_wins_over_the_index_alias_of_the_same_directory_name(): void
    {
        $inIndex = $this->makeNode('src.sub.index', 'util', 'typescript');
        $sibling = $this->makeNode('src.sub', 'util', 'typescript');
        $caller  = $this->makeNode('src.app.page', 'Page', 'typescript');

        foreach ([[$inIndex, $sibling], [$sibling, $inIndex]] as $order) {
            $result = (new CrossLanguageEdgeDetector())->detect(
                [...$order, $caller],
                [new Edge($caller->id(), 'ts_import:src.sub::util', 'util', 'import_call', Edge::RESOLVED, 3)]
            );
            self::assertSame($sibling->id(), $result[0]->to());
        }
    }

    private function reExport(string $barrel, string $public, string $sourceModule, string $name): Edge
    {
        return new Edge(
            'ts_reexport:' . $barrel . '::' . $public,
            'ts_reexport:' . $sourceModule . '::' . $name,
            $public,
            'ts_reexport',
            Edge::RESOLVED,
            1
        );
    }

    public function test_named_re_export_with_alias_leads_a_class_method_to_its_declaration(): void
    {
        $method = $this->makeNode('src.widget.Widget', 'render', 'typescript');
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$method, $caller],
            [
                $this->reExport('src.barrel.index', 'Gadget', 'src.widget', 'Widget'),
                new Edge($caller->id(), 'ts_import:src.barrel.Gadget::render', 'render', 'import_call', Edge::RESOLVED, 3),
            ]
        );

        // The directory (`./barrel`) reaches the `index` module; the pseudo-edge itself is consumed.
        self::assertCount(1, $result['edges']);
        self::assertSame($method->id(), $result['edges'][0]->to());
        self::assertFalse($result['edges'][0]->isInferred());
        self::assertSame([], $result['unresolved']);
    }

    public function test_star_re_export_chain_leads_a_function_to_its_declaration(): void
    {
        $tool   = $this->makeNode('src.lib.tools', 'tool', 'typescript');
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detect(
            [$tool, $caller],
            [
                $this->reExport('src.lib.index', '*', 'src.lib.mid', '*'),
                $this->reExport('src.lib.mid', '*', 'src.lib.tools', '*'),
                new Edge($caller->id(), 'ts_import:src.lib::tool', 'tool', 'import_call', Edge::RESOLVED, 3),
            ]
        );

        self::assertCount(1, $result);
        self::assertSame($tool->id(), $result[0]->to());
    }

    public function test_re_export_that_reaches_two_nodes_resolves_to_neither(): void
    {
        $first  = $this->makeNode('src.a', 'dup', 'typescript');
        $second = $this->makeNode('src.b', 'dup', 'typescript');
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$first, $second, $caller],
            [
                $this->reExport('src.lib.index', '*', 'src.a', '*'),
                $this->reExport('src.lib.index', '*', 'src.b', '*'),
                new Edge($caller->id(), 'ts_import:src.lib::dup', 'dup', 'import_call', Edge::RESOLVED, 3),
            ]
        );

        self::assertSame([], $result['edges']);
        self::assertCount(1, $result['unresolved']);
    }

    public function test_circular_re_exports_terminate_without_an_edge(): void
    {
        $caller = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$caller],
            [
                $this->reExport('src.a', '*', 'src.b', '*'),
                $this->reExport('src.b', '*', 'src.a', '*'),
                new Edge($caller->id(), 'ts_import:src.a::ghost', 'ghost', 'import_call', Edge::RESOLVED, 3),
            ]
        );

        self::assertSame([], $result['edges']);
        self::assertCount(1, $result['unresolved']);
    }

    public function test_detect_still_returns_only_edges(): void
    {
        $callerNode = $this->makeNode('src.app.page', 'Page', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detect(
            [$callerNode],
            [new Edge($callerNode->id(), 'ts_import:src.unknown.module::missingFn', 'missingFn', 'import_call')]
        );

        self::assertSame([], $result);
    }

    private function typeEdge(string $from, string $to, string $method): Edge
    {
        return new Edge('ts_type:' . $from, 'ts_type:' . $to, $method, 'ts_type');
    }

    public function test_inherited_method_resolves_up_the_chain_through_a_barrel(): void
    {
        $save   = $this->makeNode('src.base.Base', 'save', 'typescript');
        $caller = $this->makeNode('src.child.Leaf', 'run', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$save, $caller],
            [
                $this->reExport('src.lib.index', '*', 'src.base', '*'),
                $this->typeEdge('src.child.Mid', 'src.lib.Base', 'extends'),
                $this->typeEdge('src.child.Leaf', 'src.child.Mid', 'extends'),
                new Edge($caller->id(), 'ts_import:src.child.Leaf::save', 'save', 'import_call', Edge::RESOLVED, 3),
            ]
        );

        self::assertSame([[$caller->id(), $save->id(), 'import_call', Edge::RESOLVED]], array_map(
            fn(Edge $e) => [$e->from(), $e->to(), $e->type(), $e->confidence()],
            $result['edges']
        ));
        self::assertSame([], $result['unresolved']);
    }

    public function test_interface_call_without_implementation_stays_unresolved(): void
    {
        $caller = $this->makeNode('src.app', 'go', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$caller],
            [
                $this->typeEdge('src.port.Port', 'src.port.Port', 'interface'),
                new Edge($caller->id(), 'ts_import:src.port.Port::send', 'send', 'import_call', Edge::RESOLVED, 7),
            ]
        );

        self::assertSame([], $result['edges']);
        self::assertSame([['send', 7]], array_map(fn($c) => [$c->method, $c->line], $result['unresolved']));
    }

    public function test_cyclic_heritage_terminates_without_an_edge(): void
    {
        $caller = $this->makeNode('src.app', 'go', 'typescript');

        $result = (new CrossLanguageEdgeDetector())->detectWithUnresolved(
            [$caller],
            [
                $this->typeEdge('src.a.A', 'src.b.B', 'extends'),
                $this->typeEdge('src.b.B', 'src.a.A', 'extends'),
                $this->typeEdge('src.i.I', 'src.i.I', 'interface'),
                $this->typeEdge('src.i.I', 'src.i.J', 'extends'),
                $this->typeEdge('src.i.J', 'src.i.J', 'interface'),
                $this->typeEdge('src.i.J', 'src.i.I', 'extends'),
                new Edge($caller->id(), 'ts_import:src.a.A::m', 'm', 'import_call', Edge::RESOLVED, 1),
                new Edge($caller->id(), 'ts_import:src.i.I::m', 'm', 'import_call', Edge::RESOLVED, 2),
            ]
        );

        self::assertSame([], $result['edges']);
        self::assertCount(2, $result['unresolved']);
    }

    public function test_php_nodes_are_excluded_from_import_index(): void
    {
        // PHP node with same naming pattern — must not be confused with TS modules
        $phpNode    = $this->makeNode('src.services.Foo', 'bar', 'php');
        $callerNode = $this->makeNode('src.app.page', 'Page', 'typescript');

        $virtualEdge = new Edge(
            $callerNode->id(),
            'ts_import:src.services::Foo',
            'Foo',
            'import_call'
        );

        $detector = new CrossLanguageEdgeDetector();
        $result   = $detector->detect([$phpNode, $callerNode], [$virtualEdge]);

        // No resolution because PHP nodes are not in the import index; the placeholder is dropped
        self::assertSame([], $result);
    }
}
