<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Application\DTO\SymbolDTO;
use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use FlowEngine\Infrastructure\Analyzer\FileParser;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use FlowEngine\Infrastructure\Analyzer\TypeScriptParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParserRegressionSnapshotTest extends TestCase
{
    private string $fixtureRoot;

    protected function setUp(): void
    {
        $this->fixtureRoot = realpath(__DIR__ . '/../../fixtures/parser-regression') ?: '';
        self::assertDirectoryExists($this->fixtureRoot);
    }

    /**
     * @return iterable<string, array{0: string, 1: FileParser, 2: string}>
     */
    public static function parserCases(): iterable
    {
        $factory = new DefaultNodeFactory();
        $root = realpath(__DIR__ . '/../../fixtures/parser-regression');
        self::assertNotFalse($root);

        yield 'php' => [
            'php/Workflow.php',
            new AstParser($factory),
            'expected/php.json',
        ];

        yield 'typescript' => [
            'typescript/user.service.ts',
            new TypeScriptParser($factory, $root . '/typescript', 'typescript'),
            'expected/typescript.json',
        ];

        yield 'javascript' => [
            'javascript/widget.js',
            new TypeScriptParser($factory, $root . '/javascript', 'javascript'),
            'expected/javascript.json',
        ];

        yield 'python' => [
            'python/service.py',
            new PythonParser($factory, $root . '/python'),
            'expected/python.json',
        ];
    }

    /**
     */
    #[DataProvider('parserCases')]
    public function test_parser_output_matches_regression_snapshot(
        string $fixture,
        FileParser $parser,
        string $expectedSnapshot
    ): void {
        $file = $this->fixtureRoot . '/' . $fixture;
        self::assertFileExists($file);

        $expectedFile = $this->fixtureRoot . '/' . $expectedSnapshot;
        self::assertFileExists($expectedFile);

        $actual = $this->normalizeParserResult($parser->parse($file));
        $expected = json_decode(
            file_get_contents($expectedFile) ?: '',
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame($expected, $actual);
    }

    #[DataProvider('parserCases')]
    public function test_parser_output_and_snapshot_are_never_empty(
        string $fixture,
        FileParser $parser,
        string $expectedSnapshot
    ): void {
        $file = $this->fixtureRoot . '/' . $fixture;
        self::assertFileExists($file);

        $actual = $this->normalizeParserResult($parser->parse($file));
        self::assertNotSame([], $actual['nodes'], "Parser returned no nodes for {$fixture}");

        $expected = json_decode(
            file_get_contents($this->fixtureRoot . '/' . $expectedSnapshot) ?: '',
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertNotSame([], $expected['nodes'], "Snapshot {$expectedSnapshot} has no nodes");
    }

    /**
     * @param array{nodes?: Node[], edges?: Edge[], symbols?: SymbolDTO[]} $result
     * @return array<string, mixed>
     */
    private function normalizeParserResult(array $result): array
    {
        $nodes = array_map(
            fn(Node $node): array => [
                'id' => $node->id(),
                'class' => $node->class(),
                'method' => $node->method(),
                'file' => $this->relativeFixturePath($node->file()),
                'line' => $node->line(),
                'language' => $node->language(),
                'metadata' => $this->sortValue($node->metadata()),
            ],
            $result['nodes'] ?? []
        );

        $edges = array_map(
            fn(Edge $edge): array => [
                'from' => $edge->from(),
                'to' => $edge->to(),
                'method' => $edge->method(),
                'type' => $edge->type(),
            ],
            $result['edges'] ?? []
        );

        $symbols = array_map(
            function (SymbolDTO $symbol): array {
                $data = $symbol->toArray();
                $data['file'] = $this->relativeFixturePath($data['file']);
                $data['id'] = $data['kind'] . ':' . $data['file'] . '::' . $data['name'];

                return $data;
            },
            $result['symbols'] ?? []
        );

        usort($nodes, fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        usort($edges, fn(array $a, array $b): int => [$a['from'], $a['to'], $a['type'], $a['method']]
            <=> [$b['from'], $b['to'], $b['type'], $b['method']]);
        usort($symbols, fn(array $a, array $b): int => [$a['file'], $a['kind'], $a['name']]
            <=> [$b['file'], $b['kind'], $b['name']]);

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'symbols' => $symbols,
        ];
    }

    private function relativeFixturePath(string $path): string
    {
        $normalizedRoot = str_replace('\\', '/', $this->fixtureRoot);
        $normalizedPath = str_replace('\\', '/', $path);

        if (str_starts_with($normalizedPath, $normalizedRoot . '/')) {
            return substr($normalizedPath, strlen($normalizedRoot) + 1);
        }

        return $normalizedPath;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function sortValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->sortValue($item);
        }

        if (array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }

        return $value;
    }
}
