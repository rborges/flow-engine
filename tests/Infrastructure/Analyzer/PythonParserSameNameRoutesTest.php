<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\TestCase;

/** Routes register on decoration: redefining the function name does not remove the earlier route. */
final class PythonParserSameNameRoutesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/python-same-name-routes-' . uniqid();
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/main.py');
        @rmdir($this->root);
    }

    public function test_each_route_keeps_its_own_node_and_edges(): void
    {
        $result = $this->parse(<<<'PY'
def one():
    return 1

def two():
    return 2

@app.post("/first")
def handler():
    return one()

@app.post("/second")
def handler():
    return two()

def caller():
    return handler()
PY);

        $paths = [];
        foreach ($result['nodes'] as $node) {
            if ($node->method() === 'handler') {
                $paths[$node->id()] = $node->metadata()['http_path'] ?? null;
            }
        }
        self::assertSame([
            'python:main@POST:/first::handler' => '/first',
            'python:main::handler' => '/second',
        ], $paths);

        $edges = array_map(static fn($edge): string => $edge->from() . ' > ' . $edge->to(), $result['edges']);
        self::assertSame([
            'python:main@POST:/first::handler > python:main::one',
            'python:main::handler > python:main::two',
            'python:main::caller > python:main::handler',
        ], $edges);
    }

    public function test_routers_that_share_method_and_path_keep_every_route(): void
    {
        $result = $this->parse(<<<'PY'
def one():
    return 1

@users.get("/")
def index():
    return one()

@orders.get("/")
def index():
    return 2

@items.get("/")
def index():
    return 3
PY);

        self::assertSame(
            ['python:main::one', 'python:main@GET:/::index', 'python:main@GET:/#2::index', 'python:main::index'],
            array_map(static fn($node): string => $node->id(), $result['nodes'])
        );
        self::assertSame('python:main@GET:/::index', $result['edges'][0]->from());
    }

    public function test_unresolved_calls_stay_on_the_route_that_makes_them(): void
    {
        $result = $this->parse(<<<'PY'
@app.get("/first")
def handler(client):
    return client.fetch()

@app.get("/second")
def handler():
    return 2
PY);

        self::assertSame(
            ['python:main@GET:/first::handler'],
            array_map(static fn($call): string => $call->fromNodeId, $result['unresolved'])
        );
    }

    public function test_a_route_followed_by_a_plain_function_of_the_same_name_is_kept(): void
    {
        $result = $this->parse(<<<'PY'
@app.get("/items")
def items():
    return 1

def items():
    return 2
PY);

        self::assertSame(
            ['python:main@GET:/items::items', 'python:main::items'],
            array_map(static fn($node): string => $node->id(), $result['nodes'])
        );
    }

    public function test_redefined_plain_functions_keep_the_unqualified_id(): void
    {
        $result = $this->parse(<<<'PY'
def build():
    return 1

def build():
    return 2
PY);

        self::assertSame(
            ['python:main::build'],
            array_values(array_unique(array_map(static fn($node): string => $node->id(), $result['nodes'])))
        );
    }

    /** @return array<string, mixed> */
    private function parse(string $code): array
    {
        $file = $this->root . '/main.py';
        file_put_contents($file, $code);

        return (new PythonParser(new DefaultNodeFactory(), $this->root))->parse($file);
    }
}
