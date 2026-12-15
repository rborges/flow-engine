<?php

declare(strict_types=1);

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Node;

use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The path of a FastAPI route is the one it is served at: every router prefix on the way to the app. */
final class PythonParserRouterPrefixTest extends TestCase
{
    private const USERS = "from fastapi import APIRouter\n\nrouter = APIRouter(prefix='/users')\n\n@router.get('/{id}')\ndef show(id):\n    return id\n";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('flow-engine-router-prefix-', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    /** @return array<string, array{array<string, string>, string}> other files => path of `show` */
    public static function mounts(): array
    {
        $import = "from fastapi import FastAPI\nfrom api.users import router as users\n\napp = FastAPI()\n";

        return [
            'not mounted' => [[], '/users/{id}'],
            'mounted without prefix' => [['main.py' => $import . "app.include_router(users)\n"], '/users/{id}'],
            'mounted with prefix' => [['main.py' => $import . "app.include_router(users, prefix='/api')\n"], '/api/users/{id}'],
            'mounted over several lines' => [['main.py' => $import . "app.include_router(\n    users,  # (users)\n    tags=['a', 'b'],\n    prefix=\"/api\",\n)\n"], '/api/users/{id}'],
            'router as keyword' => [['main.py' => $import . "app.include_router(prefix='/api', router=users)\n"], '/api/users/{id}'],
            'mounted in a factory' => [['main.py' => "from api.users import router as users\n\ndef create():\n    app = FastAPI()\n    app.include_router(users, prefix='/api')\n    return app\n"], '/api/users/{id}'],
            'parent router of a factory' => [['main.py' => "from api.users import router as users\n\ndef create():\n    app = FastAPI()\n    api = APIRouter(\n        prefix='/api',\n    )\n    api.include_router(users, prefix='/v1')\n    app.include_router(api)\n    return app\n"], '/api/v1/users/{id}'],
            'same local name in two factories' => [['main.py' => "from api.users import router as users\n\ndef one():\n    api = APIRouter(prefix='/one')\n    api.include_router(users)\n\ndef two():\n    api = APIRouter(prefix='/two')\n    return api\n"], '/users/{id}'],
            'parent router built by a function' => [['main.py' => "from api.users import router as users\n\napi = build_router()\napi.include_router(users, prefix='/v1')\n"], '/users/{id}'],
            'parent router from outside the project' => [['main.py' => "from shared.http import api_router\nfrom api.users import router as users\n\napi_router.include_router(users, prefix='/v1')\n"], '/users/{id}'],
            'parent router as annotated parameter' => [['main.py' => "from api.users import router as users\n\ndef register(api: APIRouter):\n    api.include_router(users, prefix='/v1')\n"], '/users/{id}'],
            'annotated parent router' => [['main.py' => "from api.users import router as users\n\napi: APIRouter = build()\napi.include_router(users, prefix='/v1')\n"], '/users/{id}'],
            'parent router built in another file' => [[
                'base.py' => "base = build_router()\n",
                'main.py' => "from base import base\nfrom api.users import router as users\n\nbase.include_router(users, prefix='/v1')\n",
            ], '/users/{id}'],
            'application of another file' => [[
                'base.py' => "from fastapi import FastAPI\n\napp = FastAPI()\n",
                'main.py' => "from base import app\nfrom api.users import router as users\n\napp.include_router(users, prefix='/v1')\n",
            ], '/v1/users/{id}'],
            'same name in the module and in a function' => [['main.py' => "from api.users import router as users\n\napi = APIRouter(prefix='/one')\n\ndef create():\n    api = APIRouter(prefix='/two')\n    api.include_router(users)\n"], '/users/{id}'],
            'application and router with the same name' => [['main.py' => "from api.users import router as users\n\napi = FastAPI()\napi.include_router(users)\n\ndef create():\n    api = APIRouter(prefix='/x')\n    return api\n"], '/users/{id}'],
            'parent router in an attribute' => [['main.py' => "from api.users import router as users\n\nclass Server:\n    def __init__(self):\n        self.api = APIRouter(prefix='/x')\n        self.api.include_router(users, prefix='/v1')\n"], '/users/{id}'],
            'application in an attribute' => [['main.py' => "from api.users import router as users\n\nclass Server:\n    def __init__(self):\n        self.api = FastAPI()\n        self.api.include_router(users, prefix='/v1')\n"], '/v1/users/{id}'],
            'parent that may be a router' => [['main.py' => "from api.users import router as users\n\ndef register(api: FastAPI | APIRouter):\n    api.include_router(users, prefix='/v1')\n"], '/users/{id}'],
            'optional parent router' => [['main.py' => "from api.users import router as users\n\ndef register(api: Optional[APIRouter]):\n    api.include_router(users, prefix='/v1')\n"], '/users/{id}'],
            'application beside a router parameter' => [['main.py' => "from api.users import router as users\n\ndef register(api: FastAPI, other: APIRouter):\n    api.include_router(users, prefix='/v1')\n"], '/v1/users/{id}'],
            'application and router with the same name in two functions' => [['main.py' => "from api.users import router as users\n\ndef create_app():\n    api = FastAPI()\n    api.include_router(users)\n\ndef build():\n    api = APIRouter(prefix='/x')\n    return api\n"], '/users/{id}'],
            'application built by a function' => [['main.py' => "from api.users import router as users\n\napp = create_app()\napp.include_router(users, prefix='/api')\n"], '/api/users/{id}'],
            'application as parameter' => [['main.py' => "from api.users import router as users\n\ndef register(app):\n    app.include_router(users, prefix='/api')\n"], '/api/users/{id}'],
            'module attribute' => [['main.py' => "from api import users\n\napp.include_router(users.router, prefix='/api')\n"], '/api/users/{id}'],
            'dotted module' => [['main.py' => "import api.users\n\napp.include_router(api.users.router, prefix='/api')\n"], '/api/users/{id}'],
            'package re-export' => [[
                'api/__init__.py' => "from .users import router as users_router\n",
                'main.py' => "from api import users_router\n\napp.include_router(users_router, prefix='/api')\n",
            ], '/api/users/{id}'],
            'nested routers' => [[
                'api/v1.py' => "from fastapi import APIRouter\nfrom api.users import router as users\n\nrouter = APIRouter(prefix='/v1')\nrouter.include_router(users, prefix='/admin')\n",
                'main.py' => "from api.v1 import router\n\napp.include_router(router, prefix='/api')\n",
            ], '/api/v1/admin/users/{id}'],
            'parent router imported' => [[
                'api/base.py' => "from fastapi import APIRouter\n\nbase = APIRouter(prefix='/v1')\n",
                'main.py' => "from api.base import base\nfrom api.users import router as users\n\nbase.include_router(users)\napp.include_router(base, prefix='/api')\n",
            ], '/api/v1/users/{id}'],
            'same path from two apps' => [[
                'main.py' => $import . "app.include_router(users, prefix='/api')\n",
                'other.py' => $import . "app.include_router(users, prefix='/api')\n",
            ], '/api/users/{id}'],
            'two different paths' => [[
                'main.py' => $import . "app.include_router(users, prefix='/v1')\napp.include_router(users, prefix='/v2')\n",
            ], '/users/{id}'],
            'prefix that is not a literal' => [['main.py' => $import . "app.include_router(users, prefix=settings.API)\n"], '/users/{id}'],
            'test application' => [[
                'main.py' => $import . "app.include_router(users, prefix='/api')\n",
                'tests/test_users.py' => $import . "app.include_router(users)\n",
            ], '/api/users/{id}'],
            'commented out' => [['main.py' => $import . "# app.include_router(users, prefix='/no')\n'''\napp.include_router(users, prefix='/no')\n'''\n"], '/users/{id}'],
            'routers that include each other' => [[
                'api/loop.py' => "from fastapi import APIRouter\nfrom api.users import router as users\n\nloop = APIRouter(prefix='/loop')\nloop.include_router(users)\nusers.include_router(loop)\n",
            ], '/users/{id}'],
        ];
    }

    /** @param array<string, string> $files */
    #[DataProvider('mounts')]
    public function test_the_path_has_the_prefixes_of_the_routers_above(array $files, string $path): void
    {
        $nodes = $this->parse('api/users.py', ['api/users.py' => self::USERS] + $files);

        self::assertSame($path, $nodes['show']->metadata()['http_path'] ?? null);
        self::assertSame('python:api.users::show', $nodes['show']->id());
    }

    public function test_a_second_analysis_reads_the_mounts_again(): void
    {
        $files = ['api/users.py' => self::USERS, 'main.py' => "from api.users import router\n\napp.include_router(router, prefix='/v1')\n"];
        $parser = new PythonParser(new DefaultNodeFactory(), $this->root);
        $path = function (array $files) use ($parser): ?string {
            $parser->restrictToProjectFiles($this->write($files));

            return $parser->parse($this->root . '/api/users.py')['nodes'][0]->metadata()['http_path'] ?? null;
        };

        self::assertSame('/v1/users/{id}', $path($files));
        self::assertSame('/v20/users/{id}', $path(['main.py' => str_replace('/v1', '/v20', $files['main.py'])] + $files));
    }

    public function test_each_router_of_a_file_keeps_its_own_prefix(): void
    {
        $nodes = $this->parse('main.py', ['main.py' => "from fastapi import APIRouter, FastAPI\n\napp = FastAPI()\na = APIRouter(prefix='/a')\nb = APIRouter()\n\n"
            . "@a.get('/')\ndef one():\n    return 1\n\n@a.get('')\ndef two():\n    return 2\n\n@b.get('/x')\ndef three():\n    return 3\n\n@app.get('/y')\ndef four():\n    return 4\n\n"
            . "app.include_router(a)\napp.include_router(b, prefix='/b')\n"]);

        self::assertSame(['one' => '/a/', 'two' => '/a', 'three' => '/b/x', 'four' => '/y'], array_map(static fn(Node $node): ?string => $node->metadata()['http_path'] ?? null, $nodes));
    }

    /** The id is stored in snapshots and catalogs: it follows the decorator, not where the router is mounted. */
    public function test_the_id_of_a_route_with_a_repeated_name_does_not_change_with_the_prefix(): void
    {
        $source = static fn(string $router): string => "from fastapi import APIRouter\n\nrouter = {$router}\n\n@router.get('/x')\ndef same():\n    return 1\n\n@router.post('/x')\ndef same():\n    return 2\n";
        $ids = fn(string $router): array => array_map(static fn(Node $node): string => $node->id(), $this->parseAll('a.py', ['a.py' => $source($router)]));

        self::assertSame($ids('APIRouter()'), $ids("APIRouter(prefix='/p')"));
    }

    /**
     * @param array<string, string> $files
     * @return array<string, Node> by function name
     */
    private function parse(string $file, array $files): array
    {
        $byName = [];
        foreach ($this->parseAll($file, $files) as $node) {
            $byName[$node->method()] = $node;
        }

        return $byName;
    }

    /**
     * @param array<string, string> $files
     * @return Node[]
     */
    private function parseAll(string $file, array $files): array
    {
        $parser = new PythonParser(new DefaultNodeFactory(), $this->root);
        $parser->restrictToProjectFiles($this->write($files));

        return $parser->parse($this->root . '/' . $file)['nodes'];
    }

    /**
     * @param array<string, string> $files
     * @return string[] paths written
     */
    private function write(array $files): array
    {
        $paths = [];
        foreach ($files as $name => $source) {
            $path = $this->root . '/' . $name;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $source);
            $paths[] = $path;
        }

        return $paths;
    }
}
