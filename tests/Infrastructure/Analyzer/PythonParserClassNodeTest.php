<?php

declare(strict_types=1);

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\AI\Export\FlowDiagramGenerator;
use FlowEngine\Application\ProjectMap\ProjectFindBuilder;
use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Application\UseCase\LookupNodesBySymbol;
use FlowEngine\Domain\Analysis\ComplexityAnalyzer;
use FlowEngine\Domain\Analysis\MetricsAnalyzer;
use FlowEngine\Domain\Analysis\OrphanCodeDetector;
use FlowEngine\Domain\Contracts\FlowRepository;
use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\FlowTracer;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use FlowEngine\Infrastructure\Cache\FlowSnapshotSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A class without a project `__init__` (schema, dataclass, enum, exception) is a node its constructions link to. */
final class PythonParserClassNodeTest extends TestCase
{
    private const MODELS = "from pydantic import BaseModel\n\n\nclass Schema(BaseModel):\n    name: str\n\n    def label(self):\n        return self.name\n\n\n"
        . "class Plain:\n    pass\n\n\nclass Base:\n    def __init__(self):\n        self.x = 1\n\n\nclass Child(Base):\n    pass\n\n\nclass JobCommandHandler(BaseModel):\n    name: str\n";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('flow-engine-class-node-', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->root . '/*') ?: []);
        rmdir($this->root);
    }

    public function test_only_a_class_without_a_project_constructor_is_a_node(): void
    {
        $nodes = array_filter($this->flow('')->nodes(), static fn(Node $n): bool => $n->type() === 'class');

        $this->assertSame(
            ['python:models.Schema::__class' => 4, 'python:models.Plain::__class' => 11, 'python:models.JobCommandHandler::__class' => 24],
            array_combine(
                array_map(static fn(Node $n): string => $n->id(), $nodes),
                array_map(static fn(Node $n): ?int => $n->line(), $nodes)
            )
        );
    }

    /** @return array<string, array{string, string[]}> file => targets of its calls */
    public static function constructions(): array
    {
        return [
            'imported class' => ["from models import Schema\n\ndef run():\n    return Schema(name='a')\n", ['python:models.Schema::__class']],
            'imported with alias' => ["from models import Schema as S\n\ndef run():\n    return S(name='a')\n", ['python:models.Schema::__class']],
            'through the module' => ["import models\n\ndef run():\n    return models.Schema(name='a')\n", ['python:models.Schema::__class']],
            'class of the same file' => ["class Own:\n    pass\n\ndef run():\n    return Own()\n", ['python:app.Own::__class']],
            'raised' => ["class Failure(Exception):\n    pass\n\ndef run():\n    raise Failure('x')\n", ['python:app.Failure::__class']],
            'construction and method' => ["from models import Schema\n\ndef run():\n    return Schema(name='a').label()\n", ['python:models.Schema::__class', 'python:models.Schema::label']],
            'inherited constructor' => ["from models import Child\n\ndef run():\n    return Child()\n", ['python:models.Base::__init__']],
            'own constructor' => ["from models import Base\n\ndef run():\n    return Base()\n", ['python:models.Base::__init__']],
            'generic parent with a constructor' => ["from models import Base, T\n\nclass Typed(Base[T]):\n    pass\n\ndef run():\n    return Typed()\n", ['python:models.Base::__init__']],
            'exported again by a package' => ["import pack\n\ndef run():\n    return pack.Schema(name='a')\n", ['python:models.Schema::__class']],
            'class local to the function' => ["from models import Schema\n\ndef run():\n    class Schema:\n        pass\n    return Schema()\n", []],
            'annotation is not a construction' => ["from models import Schema\n\ndef run(body: Schema):\n    return body\n", []],
            'parameter with the name of the class' => ["from models import Schema\n\ndef run(Schema):\n    return Schema()\n", []],
            'class header is not a construction' => ["from models import Schema\n\nclass More(Schema):\n    pass\n\ndef run():\n    return 1\n", []],
        ];
    }

    /** @param string[] $targets */
    #[DataProvider('constructions')]
    public function test_a_construction_links_to_the_class(string $code, array $targets): void
    {
        $found = array_map(static fn(Edge $e): string => $e->to(), array_filter(
            $this->flow($code)->edges(),
            static fn(Edge $e): bool => str_starts_with($e->from(), 'python:app')
        ));
        sort($found);

        $this->assertSame($targets, $found);
    }

    public function test_it_is_not_an_orphan_an_entrypoint_or_a_complexity_entry(): void
    {
        $flow = $this->flow("def main():\n    return 1\n\nif __name__ == '__main__':\n    main()\n");
        $detector = new OrphanCodeDetector($flow, new MetricsAnalyzer($flow));
        $ids = [
            ...array_map(static fn($o): string => $o->nodeId, [...$detector->orphanMethods(), ...$detector->suspiciousLeafNodes()]),
            ...array_map(static fn(Node $n): string => $n->id(), [...$flow->query()->entrypoints()->all(), ...(new ProjectMapBuilder())->actionableEntrypoints($flow)]),
            ...array_keys((new ComplexityAnalyzer($flow))->analyzeAll()),
        ];

        $this->assertContains('python:models.Schema::label', $ids);
        $this->assertSame([], array_values(array_filter($ids, static fn(string $id): bool => str_ends_with($id, '::__class'))));
    }

    public function test_it_does_not_dilute_the_percentage_of_orphans(): void
    {
        $flow = $this->flow('');
        $withoutClasses = new Flow(array_values(array_filter($flow->nodes(), static fn(Node $n): bool => $n->type() !== 'class')), $flow->edges());
        $percentage = static fn(Flow $f): float => (new OrphanCodeDetector($f, new MetricsAnalyzer($f)))->stats()['percentageOrphans'];

        $this->assertGreaterThan(0, $percentage($flow));
        $this->assertSame($percentage($withoutClasses), $percentage($flow));
    }

    public function test_the_name_of_a_class_does_not_make_a_project_have_entrypoints(): void
    {
        $flow = $this->flow('');

        $this->assertFalse((new OrphanCodeDetector($flow, new MetricsAnalyzer($flow)))->hasDetectedEntrypoints());
    }

    public function test_the_lookup_of_the_class_does_not_list_a_method_that_does_not_exist(): void
    {
        $repository = $this->createStub(FlowRepository::class);
        $repository->method('getFlow')->willReturn($this->flow("from models import Schema\n\ndef run():\n    return Schema(name='a')\n"));

        $match = (new LookupNodesBySymbol($repository))->execute('Schema', 'class')->matches[0];

        $this->assertSame(['label'], array_values($match['methods']));
        $this->assertSame(1, $match['fan_in']);
    }

    public function test_the_find_gives_the_id_of_the_class_node_apart_from_the_methods(): void
    {
        $match = (new ProjectFindBuilder())->findInProject($this->root, $this->flow(''), 'Schema', 'class', 10)['matches'][0];

        $this->assertSame(['label'], $match['methods']);
        $this->assertSame('python:models.Schema::__class', $match['class_node']);
    }

    public function test_the_synthetic_member_is_not_a_name_to_search(): void
    {
        foreach ([null, 'method'] as $type) {
            $this->assertSame([], (new ProjectFindBuilder())->findInProject($this->root, $this->flow(''), '__class', $type, 10)['matches']);
        }
    }

    public function test_the_name_of_a_class_does_not_classify_it_as_an_entrypoint(): void
    {
        foreach ($this->flow('')->nodes() as $node) {
            $this->assertSame('custom', (new ProjectMapBuilder())->classifyEntrypoint($node), $node->id());
        }
    }

    public function test_a_diagram_does_not_show_a_method_that_does_not_exist(): void
    {
        $flow = $this->flow("from models import Schema\n\ndef run():\n    return Schema(name='a')\n");
        $generator = new FlowDiagramGenerator();

        $diagrams = $generator->flowchart($flow, new FlowTracer($flow), 'python:app::run') . $generator->componentDiagram($flow) . $generator->classDiagram($flow);

        $this->assertStringContainsString('models.Schema', $diagrams);
        $this->assertStringNotContainsString('__class()', $diagrams);
    }

    public function test_a_class_built_in_many_places_is_not_a_hotspot(): void
    {
        $callers = '';
        for ($i = 0; $i < 60; $i++) {
            $callers .= "def run{$i}():\n    return Schema(name='a')\n\n";
        }
        $flow = $this->flow("from models import Schema\n\n" . $callers);
        $metrics = new MetricsAnalyzer($flow);

        $this->assertSame(60, $metrics->metricsFor('python:models.Schema::__class')->fanIn);
        $this->assertSame([], $metrics->hotspots());
        $this->assertSame(0, $metrics->stats()['maxFanIn']);
    }

    public function test_the_cache_keeps_the_type(): void
    {
        $serializer = new FlowSnapshotSerializer();
        $restored = $serializer->toFlow($serializer->toArray($this->flow('')));

        $this->assertContains('class', array_map(static fn(Node $n): string => $n->type(), $restored->nodes()));
    }

    private function flow(string $code): Flow
    {
        $files = ['models' => $this->root . DIRECTORY_SEPARATOR . 'models.py', 'app' => $this->root . DIRECTORY_SEPARATOR . 'app.py', 'pack' => $this->root . DIRECTORY_SEPARATOR . 'pack.py'];
        file_put_contents($files['models'], self::MODELS);
        file_put_contents($files['app'], $code);
        file_put_contents($files['pack'], "from models import Schema\n");

        $parser = new PythonParser(new DefaultNodeFactory(), $this->root);
        $parser->restrictToProjectFiles(array_values($files));
        $parsed = array_map($parser->parse(...), array_values($files));

        return new Flow(array_merge(...array_column($parsed, 'nodes')), array_merge(...array_column($parsed, 'edges')));
    }
}
