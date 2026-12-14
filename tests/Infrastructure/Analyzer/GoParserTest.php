<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\GoParser;
use PHPUnit\Framework\TestCase;

final class GoParserTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/go-parser-test-' . uniqid();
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
        file_put_contents($path, $content);
        return $path;
    }

    private function makeParser(): GoParser
    {
        return new GoParser(new DefaultNodeFactory(), $this->tempDir);
    }

    // -------------------------------------------------------------------------

    public function test_resolves_realpath_once_per_file_not_per_declaration(): void
    {
        mkdir($this->tempDir . '/internal/users', 0777, true);
        $file = $this->createTempFile('internal/users/service.go', <<<'GO'
package users

type UserService struct{}

func (s *UserService) GetUser() {}
func (s *UserService) ListUsers() {}
func NewService() *UserService { return nil }
GO);

        $calls = [];
        $parser = new GoParser(
            new DefaultNodeFactory(),
            $this->tempDir,
            static function (string $path) use (&$calls): string|false {
                $calls[] = $path;
                return realpath($path);
            },
        );

        $first = $parser->parse($file);
        $parser->parse($file);

        $this->assertCount(3, $first['nodes']);
        $this->assertSame(2, count(array_keys($calls, $file, true)), 'one realpath per parse of the file');
        $this->assertSame(1, count(array_keys($calls, $this->tempDir, true)), 'project root resolved once per parser');
        $ids = array_map(static fn($n) => $n->id(), $first['nodes']);
        $this->assertContains('go:~path~.internal.users.UserService::GetUser', $ids);
    }


    public function test_detects_exported_package_function(): void
    {
        $file = $this->createTempFile('handlers.go', <<<'GO'
package main

func Hello(w http.ResponseWriter, r *http.Request) {
    fmt.Fprintln(w, "Hello")
}
GO);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        self::assertContains('go:main::Hello', $ids);
    }

    public function test_main_of_package_main_is_a_cli_entrypoint_that_calls_exported_functions(): void
    {
        $file = $this->createTempFile('main.go', <<<'GO'
package main

func Helper() int { return 1 }

func main() {
    Helper()
}
GO);

        $result = $this->makeParser()->parse($file);

        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->id()] = $node;
        }
        self::assertArrayHasKey('go:main::main', $nodes);
        self::assertSame('cli', $nodes['go:main::main']->metadata()['entrypoint_type']);
        self::assertSame(
            [['go:main::main', 'go:main::Helper']],
            array_map(static fn($e) => [$e->from(), $e->to()], $result['edges'])
        );
    }

    public function test_main_outside_package_main_is_not_an_entrypoint(): void
    {
        $file = $this->createTempFile('lib.go', "package lib\n\nfunc main() {}\n");

        self::assertSame([], $this->makeParser()->parse($file)['nodes']);
    }

    public function test_detects_struct_method(): void
    {
        $file = $this->createTempFile('service.go', <<<'GO'
package users

type UserService struct{}

func (s *UserService) GetUser(id string) *User {
    return nil
}
GO);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        self::assertContains('go:users.UserService::GetUser', $ids);
    }

    public function test_package_name_in_node_id(): void
    {
        $file = $this->createTempFile('api.go', <<<'GO'
package api

func HandleRequest(w http.ResponseWriter, r *http.Request) {
    return
}
GO);

        $result = $this->makeParser()->parse($file);

        $ids = array_map(fn($n) => $n->id(), $result['nodes']);
        self::assertContains('go:api::HandleRequest', $ids);
    }

    public function test_nested_directories_disambiguate_equal_package_and_function_names(): void
    {
        $firstDir = $this->tempDir . '/services/automerge';
        $secondDir = $this->tempDir . '/services/shared/automerge';
        mkdir($firstDir, 0777, true);
        mkdir($secondDir, 0777, true);
        $source = "package automerge\n\nfunc TestMain() {}\n";
        file_put_contents($firstDir . '/main_test.go', $source);
        file_put_contents($secondDir . '/main_test.go', $source);

        $parser = $this->makeParser();
        $firstIds = array_map(static fn($node): string => $node->id(), $parser->parse($firstDir . '/main_test.go')['nodes']);
        $secondIds = array_map(static fn($node): string => $node->id(), $parser->parse($secondDir . '/main_test.go')['nodes']);

        self::assertContains('go:~path~.services.automerge::TestMain', $firstIds);
        self::assertContains('go:~path~.services.shared.automerge::TestMain', $secondIds);
        self::assertNotSame($firstIds, $secondIds);
    }

    public function test_directory_encoding_is_collision_free(): void
    {
        $hyphenDirectory = $this->tempDir . '/foo-bar';
        $underscoreDirectory = $this->tempDir . '/foo_bar';
        mkdir($hyphenDirectory, 0777, true);
        mkdir($underscoreDirectory, 0777, true);
        file_put_contents($hyphenDirectory . '/main.go', "package first\n\nfunc Run() {}\n");
        file_put_contents($underscoreDirectory . '/main.go', "package second\n\nfunc Run() {}\n");

        $parser = $this->makeParser();
        $hyphenId = $parser->parse($hyphenDirectory . '/main.go')['nodes'][0]->id();
        $underscoreId = $parser->parse($underscoreDirectory . '/main.go')['nodes'][0]->id();

        self::assertSame('go:~path~.foo_2Dbar@first::Run', $hyphenId);
        self::assertSame('go:~path~.foo_5Fbar@second::Run', $underscoreId);
        self::assertNotSame($hyphenId, $underscoreId);
    }

    public function test_module_segments_decode_back_to_the_directory_names(): void
    {
        $directory = $this->tempDir . '/cmd/my-app_v2';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/main.go', "package main\n\nfunc Run() {}\n");

        $class = $this->makeParser()->parse($directory . '/main.go')['nodes'][0]->class();

        self::assertSame('~path~.cmd.my_2Dapp_5Fv2@main', $class);
        self::assertSame('~path~.cmd.my-app_v2@main', \FlowEngine\Domain\Flow\NodeIdCodec::decodeGoModule($class));
    }

    public function test_external_test_package_in_same_directory_has_distinct_id(): void
    {
        $directory = $this->tempDir . '/pkg/auth';
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/auth.go', "package auth\n\nfunc New() {}\n");
        file_put_contents($directory . '/auth_test.go', "package auth_test\n\nfunc New() {}\n");

        $parser = $this->makeParser();
        $productionId = $parser->parse($directory . '/auth.go')['nodes'][0]->id();
        $externalTestId = $parser->parse($directory . '/auth_test.go')['nodes'][0]->id();

        self::assertSame('go:~path~.pkg.auth::New', $productionId);
        self::assertSame('go:~path~.pkg.auth@auth_5Ftest::New', $externalTestId);
        self::assertNotSame($productionId, $externalTestId);
    }

    public function test_root_package_and_same_named_directory_have_distinct_ids(): void
    {
        $rootFile = $this->tempDir . '/root.go';
        $nestedDirectory = $this->tempDir . '/cmd';
        mkdir($nestedDirectory, 0777, true);
        file_put_contents($rootFile, "package cmd\n\nfunc Run() {}\n");
        file_put_contents($nestedDirectory . '/file.go', "package cmd\n\nfunc Run() {}\n");

        $parser = $this->makeParser();
        $rootId = $parser->parse($rootFile)['nodes'][0]->id();
        $nestedId = $parser->parse($nestedDirectory . '/file.go')['nodes'][0]->id();

        self::assertSame('go:cmd::Run', $rootId);
        self::assertSame('go:~path~.cmd::Run', $nestedId);
        self::assertNotSame($rootId, $nestedId);
    }

    public function test_constructor_remains_compatible_without_project_root(): void
    {
        $file = $this->createTempFile('compat.go', "package compat\n\nfunc Run() {}\n");
        $parser = new GoParser(new DefaultNodeFactory());

        self::assertSame('go:compat::Run', $parser->parse($file)['nodes'][0]->id());
    }

    public function test_stores_http_handler_metadata(): void
    {
        $file = $this->createTempFile('router.go', <<<'GO'
package main

func main() {
    http.HandleFunc("/api/users", GetUsers)
}

func GetUsers(w http.ResponseWriter, r *http.Request) {
    fmt.Fprintln(w, "[]")
}
GO);

        $result = $this->makeParser()->parse($file);

        $nodeMap = [];
        foreach ($result['nodes'] as $node) {
            $nodeMap[$node->id()] = $node;
        }

        $node = $nodeMap['go:main::GetUsers'] ?? null;
        self::assertNotNull($node, 'Node GetUsers not found');
        self::assertNotNull($node->metadata());
        self::assertSame('/api/users', $node->metadata()['http_path']);
    }

    public function test_stores_gin_route_metadata(): void
    {
        $file = $this->createTempFile('gin_router.go', <<<'GO'
package main

func SetupRouter(r *gin.Engine) {
    r.GET("/products", ListProducts)
}

func ListProducts(c *gin.Context) {
    c.JSON(200, gin.H{})
}
GO);

        $result = $this->makeParser()->parse($file);

        $nodeMap = [];
        foreach ($result['nodes'] as $node) {
            $nodeMap[$node->id()] = $node;
        }

        $node = $nodeMap['go:main::ListProducts'] ?? null;
        self::assertNotNull($node, 'Node ListProducts not found');
        self::assertNotNull($node->metadata());
        self::assertSame('GET', $node->metadata()['http_method']);
        self::assertSame('/products', $node->metadata()['http_path']);
    }

    public function test_unexported_function_not_detected(): void
    {
        $file = $this->createTempFile('private.go', <<<'GO'
package main

func helper() string {
    return "private"
}

func anotherHelper(x int) int {
    return x * 2
}
GO);

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['nodes'], 'Unexported functions should not become nodes');
    }

    /**
     * @param array<string, string> $files relative path => source
     * @return array{nodes: array<string, \FlowEngine\Domain\Flow\Node>, edges: string[], unresolved: \FlowEngine\Domain\Flow\UnresolvedCall[]}
     */
    private function parseProject(array $files, string $module = 'example.com/shop'): array
    {
        file_put_contents($this->tempDir . '/go.mod', "module {$module}\n\ngo 1.22\n");
        $paths = [];
        foreach ($files as $relative => $source) {
            $path = $this->tempDir . '/' . $relative;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $source);
            $paths[] = $path;
        }

        $parser = $this->makeParser();
        $parser->restrictToProjectFiles($paths);
        $result = ['nodes' => [], 'edges' => [], 'unresolved' => []];
        foreach ($paths as $path) {
            $parsed = $parser->parse($path);
            foreach ($parsed['nodes'] as $node) {
                $result['nodes'][$node->id()] = $node;
            }
            foreach ($parsed['edges'] as $edge) {
                $result['edges'][] = $edge->from() . ' -> ' . $edge->to();
            }
            foreach ($parsed['unresolved'] ?? [] as $call) {
                $result['unresolved'][] = $call;
            }
        }

        return $result;
    }

    public function test_package_qualified_call_resolves_to_the_imported_package_of_the_module(): void
    {
        $result = $this->parseProject([
            'main.go' => "package main\n\nimport \"example.com/shop/billing\"\n\nfunc main() {\n\tbilling.Charge()\n}\n",
            'billing/billing.go' => "package billing\n\nfunc Charge() {\n}\n",
        ]);

        self::assertContains('go:main::main -> go:~path~.billing::Charge', $result['edges']);
    }

    public function test_import_alias_and_grouped_imports_resolve(): void
    {
        $result = $this->parseProject([
            'cmd/app/main.go' => <<<'GO'
package main

import (
	"fmt"
	pay "example.com/shop/internal/billing"
	"example.com/shop/internal/stock"
)

func main() {
	fmt.Println("x")
	pay.Charge()
	stock.Reserve()
}
GO,
            'internal/billing/billing.go' => "package billing\n\nfunc Charge() {}\n",
            'internal/stock/stock.go' => "package stock\n\nfunc Reserve() {}\n",
        ]);

        self::assertContains('go:~path~.cmd.app@main::main -> go:~path~.internal.billing::Charge', $result['edges']);
        self::assertContains('go:~path~.cmd.app@main::main -> go:~path~.internal.stock::Reserve', $result['edges']);
        self::assertSame([], $result['unresolved'], 'fmt is outside the module: not an unresolved call');
    }

    public function test_call_to_a_function_of_the_same_package_in_another_file_resolves(): void
    {
        $result = $this->parseProject([
            'billing/charge.go' => "package billing\n\nfunc Charge() {\n\tAudit()\n}\n",
            'billing/audit.go' => "package billing\n\nfunc Audit() {}\n",
        ]);

        self::assertContains('go:~path~.billing::Charge -> go:~path~.billing::Audit', $result['edges']);
    }

    public function test_method_calls_on_typed_receivers_resolve(): void
    {
        $result = $this->parseProject([
            'billing/ledger.go' => <<<'GO'
package billing

type Ledger struct{}

type Service struct {
	ledger *Ledger
}

func NewLedger() *Ledger {
	return &Ledger{}
}

func (l *Ledger) Record() {
	l.Flush()
}

func (l *Ledger) Flush() {}

func (l *Ledger) Close() {}

func (l *Ledger) Open() {}

func ByPointer() {
	ledger := &Ledger{}
	ledger.Record()
}

func ByVar() {
	var l Ledger
	l.Flush()
}

func ByConstructor() {
	l := NewLedger()
	l.Close()
}

func (s *Service) Run() {
	s.ledger.Open()
}
GO,
        ]);

        self::assertContains('go:~path~.billing::ByPointer -> go:~path~.billing.Ledger::Record', $result['edges']);
        self::assertContains('go:~path~.billing.Ledger::Record -> go:~path~.billing.Ledger::Flush', $result['edges']);
        self::assertContains('go:~path~.billing::ByVar -> go:~path~.billing.Ledger::Flush', $result['edges']);
        self::assertContains('go:~path~.billing::ByConstructor -> go:~path~.billing.Ledger::Close', $result['edges']);
        self::assertContains('go:~path~.billing.Service::Run -> go:~path~.billing.Ledger::Open', $result['edges']);
        self::assertSame([], $result['unresolved']);
    }

    public function test_method_call_on_a_type_of_an_imported_package_resolves(): void
    {
        $result = $this->parseProject([
            'main.go' => <<<'GO'
package main

import "example.com/shop/billing"

func main() {
	a := billing.Ledger{}
	a.Record()
	b := billing.NewLedger()
	b.Close()
}
GO,
            'billing/billing.go' => <<<'GO'
package billing

type Ledger struct{}

func NewLedger() *Ledger { return &Ledger{} }

func (l *Ledger) Record() {}

func (l *Ledger) Close() {}
GO,
        ]);

        self::assertContains('go:main::main -> go:~path~.billing.Ledger::Record', $result['edges']);
        self::assertContains('go:main::main -> go:~path~.billing.Ledger::Close', $result['edges']);
        self::assertContains('go:main::main -> go:~path~.billing::NewLedger', $result['edges']);
    }

    public function test_calls_without_a_known_receiver_become_unresolved_calls(): void
    {
        $result = $this->parseProject([
            'main.go' => <<<'GO'
package main

import (
	"net/http"
	"example.com/shop/billing"
)

func Handle(w http.ResponseWriter, repo billing.Repository) {
	w.WriteHeader(200)
	repo.Save()
	billing.Missing()
}
GO,
            'billing/billing.go' => "package billing\n\ntype Repository interface {\n\tSave()\n}\n",
        ]);

        $calls = array_map(
            static fn($call): array => [$call->fromNodeId, $call->method, $call->receiver, $call->language, $call->line],
            $result['unresolved']
        );
        self::assertSame([
            ['go:main::Handle', 'Save', 'repo', 'go', 10],
            ['go:main::Handle', 'Missing', 'billing', 'go', 11],
        ], $calls);
        self::assertSame([], $result['edges']);
    }

    public function test_calls_inside_an_unexported_function_are_not_attributed_to_the_previous_function(): void
    {
        $result = $this->parseProject([
            'main.go' => "package main\n\nfunc Run() {}\n\nfunc Other() {}\n\nfunc helper() {\n\tOther()\n}\n",
        ]);

        self::assertSame([], $result['edges']);
    }

    public function test_handles_empty_file(): void
    {
        $file = $this->createTempFile('empty.go', '');

        $result = $this->makeParser()->parse($file);

        self::assertSame([], $result['nodes']);
        self::assertSame([], $result['edges']);
    }
}
