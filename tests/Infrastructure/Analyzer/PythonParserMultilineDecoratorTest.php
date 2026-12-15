<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A decorator whose arguments span lines declares the same entrypoint as the one-line form. */
final class PythonParserMultilineDecoratorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/python-multiline-decorator-' . uniqid();
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/main.py');
        @rmdir($this->root);
    }

    /** @return array<string, array{string, string, string}> */
    public static function decorators(): array
    {
        return [
            'one line' => ['@router.get("/x")', 'GET', '/x'],
            'arguments on the next lines' => ["@router.get(\n    \"/x\",\n    response_model=int,\n)", 'GET', '/x'],
            'path on the first line' => ["@router.post(\"/x\",\n             status_code=201)", 'POST', '/x'],
            'arguments at column 0' => ["@router.put(\n\"/x\",\nresponse_model=int\n)", 'PUT', '/x'],
            'comment before the path' => ["@router.get(  # was (\"/old\")\n    # \"/older\"\n    \"/x\",\n)", 'GET', '/x'],
            'nested calls' => ["@router.get(\n    \"/x\",\n    dependencies=[Depends(check(\"a\"))],\n)", 'GET', '/x'],
            'triple-quoted description' => ["@router.get(\n    \"/x\",\n    description=\"\"\"It's (open\n@router.get(\"/no\")\n    \"\"\")", 'GET', '/x'],
            'more than 80 lines' => ["@router.get(\n    \"/x\",\n    responses={\n" . str_repeat("        1: None,\n", 100) . "    },\n)", 'GET', '/x'],
            'flask methods' => ["@app.route(\n    \"/x\",\n    methods=[\n        \"GET\",\n        \"POST\",\n    ],\n)", 'GET,POST', '/x'],
            'followed by another decorator' => ["@router.get(\n    \"/x\",\n)\n@audited(\n    \"read\",\n)", 'GET', '/x'],
        ];
    }

    #[DataProvider('decorators')]
    public function test_the_route_is_an_entrypoint(string $decorator, string $method, string $path): void
    {
        $result = $this->parse($decorator . "\ndef handler():\n    return helper()\n\ndef helper():\n    return 1\n");

        self::assertSame(['python:main::handler', 'python:main::helper'], $this->ids($result));
        $metadata = $result['nodes'][0]->metadata() ?? [];
        self::assertSame(['http', $method, $path], [$metadata['entrypoint_type'] ?? null, $metadata['http_method'] ?? null, $metadata['http_path'] ?? null]);
        self::assertSame(['python:main::handler > python:main::helper'], $this->edges($result));
    }

    /** @return array<string, array{string, string}> */
    public static function emptyPaths(): array
    {
        return [
            'router on one line' => ['router = APIRouter(prefix="/items", tags=["a"])', '/items'],
            'router over several lines' => ["router = APIRouter(\n    tags=[\"a\"],\n    prefix='/items',  # (note\n)", '/items'],
            'annotated router' => ['router: APIRouter = APIRouter(prefix="/items")', '/items'],
            'qualified name' => ['router = fastapi.APIRouter(prefix="/items")', '/items'],
            'router assigned again' => ["router = APIRouter(prefix=\"/old\")\nrouter = APIRouter()", '/'],
            'router without prefix' => ['router = APIRouter()', '/'],
            'prefix of another router' => ["router = APIRouter()\nother = APIRouter(prefix=\"/no\")", '/'],
            'prefix that is not a literal' => ['router = APIRouter(prefix=BASE)', '/'],
        ];
    }

    #[DataProvider('emptyPaths')]
    public function test_an_empty_path_is_the_prefix_of_its_router(string $router, string $path): void
    {
        $result = $this->parse($router . "\n\n@router.get(\n    \"\",\n)\ndef listing():\n    return 1\n\n@router.get(\"/own\")\ndef own():\n    return 2\n");

        self::assertSame([$path, rtrim($path, '/') . '/own'], array_map(static fn($node): ?string => $node->metadata()['http_path'] ?? null, $result['nodes']));
    }

    public function test_a_command_decorator_that_spans_lines_is_a_cli_entrypoint(): void
    {
        $result = $this->parse("@app.command(\n    name=\"run\",\n)\ndef run():\n    return 1\n");

        self::assertSame('cli', $result['nodes'][0]->metadata()['entrypoint_type'] ?? null);
    }

    public function test_calls_in_the_decorator_do_not_belong_to_the_previous_function(): void
    {
        $result = $this->parse(<<<'PY'
def check():
    return 1

def previous():
    return 2

@router.get(
    "/x",
    dependencies=[Depends(check())],
)
def handler():
    return 3
PY);

        self::assertSame([], $this->edges($result));
    }

    public function test_an_unclosed_decorator_does_not_hide_the_next_function(): void
    {
        self::assertSame(['python:main::handler'], $this->ids($this->parse("@router.get(\n    \"/x\",\ndef handler():\n    return 1\n")));
    }

    public function test_a_method_decorated_over_several_lines_keeps_its_class(): void
    {
        $result = $this->parse(<<<'PY'
class Api:
    @router.get(
        "/x",
    )
    def read(self):
        return self.other()

    def other(self):
        return 1
PY);

        self::assertSame(['python:main.Api::read', 'python:main.Api::other', 'python:main.Api::__class'], $this->ids($result));
        self::assertSame('/x', $result['nodes'][0]->metadata()['http_path'] ?? null);
        self::assertSame(['python:main.Api::read > python:main.Api::other'], $this->edges($result));
    }

    /**
     * @param array<string, mixed> $result
     * @return string[]
     */
    private function ids(array $result): array
    {
        return array_map(static fn($node): string => $node->id(), $result['nodes']);
    }

    /**
     * @param array<string, mixed> $result
     * @return string[]
     */
    private function edges(array $result): array
    {
        return array_map(static fn($edge): string => $edge->from() . ' > ' . $edge->to(), $result['edges']);
    }

    /** @return array<string, mixed> */
    private function parse(string $code): array
    {
        $file = $this->root . '/main.py';
        file_put_contents($file, $code);

        return (new PythonParser(new DefaultNodeFactory(), $this->root))->parse($file);
    }
}
