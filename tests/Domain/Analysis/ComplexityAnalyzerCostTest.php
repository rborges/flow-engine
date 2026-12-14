<?php

namespace Tests\Domain\Analysis;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Analysis\ComplexityAnalyzer;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;
use Tests\Support\SyntheticPhpProject;

/**
 * Issue #47: complexity reabria e reparseava o arquivo para cada método (e duas vezes, por stats e
 * findComplexMethods). O resultado fica fixado num golden e cada arquivo é lido uma vez só.
 */
final class ComplexityAnalyzerCostTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/complexity-golden';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/complexity-cost-' . uniqid();
        mkdir($this->root . '/src/Golden', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_complexity_report_matches_the_pinned_output(): void
    {
        SyntheticPhpProject::write($this->root, 40);
        copy(self::FIXTURE . '/Shapes.php', $this->root . '/src/Golden/Shapes.php');

        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();

        $root = str_replace('\\', '/', (string) realpath($this->root)) . '/';
        $relative = fn(string $file): string => str_replace($root, '', str_replace('\\', '/', $file));
        $all = (new ComplexityAnalyzer($container->getFlow()))->analyzeAll();
        foreach ($all as $id => $row) {
            $all[$id]['file'] = $relative($row['file']);
        }
        $report = $container->analyzeComplexity()->execute()->toArray();
        foreach ($report['complexMethods'] as $i => $row) {
            $report['complexMethods'][$i]['file'] = $relative($row['file']);
        }
        $actual = ['analyzeAll' => $all, 'report' => $report];

        $golden = self::FIXTURE . '/report.json';
        if (getenv('FLOW_ENGINE_WRITE_GOLDEN') === '1') {
            file_put_contents($golden, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }

        $this->assertSame(json_decode((string) file_get_contents($golden), true), json_decode(json_encode($actual, JSON_THROW_ON_ERROR), true));
    }

    public function test_each_file_is_read_once_per_analyzer(): void
    {
        $file = $this->root . '/src/Golden/Twice.php';
        file_put_contents($file, "<?php\nclass Twice {\n public function a(\$x) { if (\$x) { return 1; } return 0; }\n public function b() { return 2; }\n}\n");

        $flow = new Flow([new Node('Twice', 'a', $file, 3), new Node('Twice', 'b', $file, 4)], []);
        $analyzer = new ComplexityAnalyzer($flow);

        $this->assertSame(2, $analyzer->calculateMethodComplexity($file, 'Twice', 'a'));

        // Reescrito depois da primeira leitura: o segundo método ainda vem da mesma leitura.
        file_put_contents($file, "<?php\nclass Twice {\n public function b(\$y) { return \$y ? (\$y ?? 1) : 0; }\n}\n");

        $this->assertSame(1, $analyzer->calculateMethodComplexity($file, 'Twice', 'b'));
        $this->assertSame(2, $analyzer->analyzeAll()['Twice::a']['complexity']);
    }
}
