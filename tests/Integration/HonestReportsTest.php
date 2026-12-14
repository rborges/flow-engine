<?php

namespace Tests\Integration;

use FlowEngine\Application\CLI\Command\BugsCommand;
use FlowEngine\Bootstrap\Container;
use FlowEngine\Console\ConsoleIO;
use PHPUnit\Framework\TestCase;

/**
 * Relatorios honestos: o que nao foi avaliado aparece como nao avaliado
 * (SPEC-RELATORIOS-HONESTOS: CA1, CA2, CA4, CA5).
 */
final class HonestReportsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-honest-' . uniqid('', true);
        mkdir($this->root, 0777, true);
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

    private function project(array $files, array $extensions = ['py'], array $extraConfig = []): Container
    {
        file_put_contents($this->root . '/flow-engine.json', (string) json_encode(array_merge([
            'version' => '1.0',
            'context' => ['type' => 'composer'],
            'scan' => ['include' => ['.'], 'exclude' => ['vendor'], 'extensions' => $extensions],
        ], $extraConfig)));

        foreach ($files as $name => $content) {
            file_put_contents($this->root . '/' . $name, $content);
        }

        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();

        return $container;
    }

    private const PYTHON_SCRIPT = <<<'PY'
def helper(a, b):
    return a + b


def other(c):
    return c
PY;

    public function test_python_project_without_layers_is_not_evaluated(): void
    {
        $report = $this->project(['tool.py' => self::PYTHON_SCRIPT])->analyzeArchitecture()->execute()->toArray();

        self::assertSame('not_evaluated', $report['status']);
        self::assertNull($report['isClean']);
        self::assertSame('no layers configured', $report['reason']);
        self::assertSame(0, $report['coverage']['classified']);
        self::assertNotEmpty($report['warnings']);
    }

    public function test_configured_layers_that_match_nothing_say_so(): void
    {
        $container = $this->project(
            ['tool.py' => self::PYTHON_SCRIPT],
            ['py'],
            ['architecture' => ['layers' => ['Domain' => ['Nothing\\Here\\']]]]
        );

        $report = $container->analyzeArchitecture()->execute()->toArray();

        self::assertSame('not_evaluated', $report['status']);
        self::assertSame('no node matched a layer', $report['reason']);
    }

    public function test_invalid_unknown_threshold_warns_instead_of_silently_using_the_default(): void
    {
        foreach ([2, -0.1, 'high', [0.3]] as $invalid) {
            $report = $this->project(
                ['tool.py' => self::PYTHON_SCRIPT],
                ['py'],
                ['architecture' => ['layers' => ['Core' => ['python:tool']], 'unknownThreshold' => $invalid]]
            )->analyzeArchitecture()->execute()->toArray();

            $warnings = implode("\n", $report['warnings'] ?? []);
            self::assertStringContainsString('architecture.unknownThreshold', $warnings, json_encode($invalid));
            self::assertStringContainsString('0.5', $warnings);
        }
    }

    public function test_valid_unknown_threshold_adds_no_warning(): void
    {
        $report = $this->project(
            ['tool.py' => self::PYTHON_SCRIPT],
            ['py'],
            ['architecture' => ['layers' => ['Core' => ['python:tool']], 'unknownThreshold' => 0.9]]
        )->analyzeArchitecture()->execute()->toArray();

        self::assertStringNotContainsString('unknownThreshold', implode("\n", $report['warnings'] ?? []));
    }

    public function test_gate_exits_non_zero_when_architecture_is_not_evaluated(): void
    {
        $container = $this->project(['tool.py' => self::PYTHON_SCRIPT]);

        $dto = $container->predictViolations()->execute('any');

        self::assertTrue($dto->shouldFail);
        self::assertSame('not_evaluated', $dto->status);
        self::assertNull($dto->isClean);
        self::assertSame('not_evaluated', $dto->toArray()['status']);
    }

    public function test_gate_command_exits_non_zero_and_says_not_evaluated(): void
    {
        $this->project(['tool.py' => self::PYTHON_SCRIPT]);

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/engine.php', 'architecture-gate', $this->root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(1, $exit);
        self::assertStringContainsString('"status": "not_evaluated"', $stdout);
        self::assertStringContainsString('NOT EVALUATED', $stderr);
    }

    public function test_python_function_called_at_module_level_counts_as_the_entrypoint(): void
    {
        $report = $this->project(['tool.py' => "def helper():\n    return 1\n\n\ndef unused():\n    return 2\n\n\ndef main():\n    helper()\n\n\nmain()\n"])
            ->analyzeOrphans()->execute()->toArray();

        self::assertSame('ok', $report['status']);
        self::assertSame(['python:tool::unused'], array_column($report['orphans'], 'nodeId'));
    }

    public function test_orphans_of_a_flow_with_no_nodes_is_empty_not_no_entrypoints(): void
    {
        $report = $this->project([], ['py'])->analyzeOrphans()->execute()->toArray();

        self::assertSame('empty', $report['status']);
        self::assertStringContainsString('context.type/scan.include', (string) $report['suggestion']);
        self::assertNotEmpty($report['warnings']);
    }

    public function test_project_without_entrypoint_has_no_safe_to_remove_candidates(): void
    {
        $report = $this->project(['tool.py' => self::PYTHON_SCRIPT])->analyzeOrphans()->execute()->toArray();

        self::assertSame('no_entrypoints', $report['status']);
        self::assertNotEmpty($report['orphans']);
        self::assertSame([], array_filter($report['orphans'], fn (array $o) => $o['safeToRemove']));
        self::assertSame(0, $report['highConfidenceOrphans']);
        self::assertStringContainsString('entrypoints.patterns', $report['suggestion']);
    }

    public function test_configured_entrypoint_pattern_restores_orphan_report(): void
    {
        $container = $this->project(
            ['tool.py' => self::PYTHON_SCRIPT],
            ['py'],
            ['entrypoints' => ['patterns' => ['other']]]
        );

        $report = $container->analyzeOrphans()->execute()->toArray();

        self::assertSame('ok', $report['status']);
        self::assertNotEmpty(array_filter($report['orphans'], fn (array $o) => $o['safeToRemove']));
    }

    public function test_nodes_without_a_branch_counter_have_no_computed_complexity(): void
    {
        $container = $this->project([
            'svc.go' => "package svc\n\nfunc Run(x int) int {\n\tif x > 1 {\n\t\treturn 2\n\t}\n\treturn 1\n}\n",
        ], ['go']);

        $report = $container->analyzeComplexity()->execute()->toArray();

        self::assertGreaterThan(0, $report['notComputed']['go']);
        self::assertSame(0, array_sum($report['byLevel']), 'no LOW for nodes that were not measured');
        self::assertNull($report['avgComplexity']);
        self::assertNull($report['maxComplexity']);
        self::assertNull($report['minComplexity']);
    }

    public function test_typescript_and_javascript_branches_are_counted(): void
    {
        $container = $this->project([
            'svc.ts' => "export class Svc {\n  run(x: number): number {\n    if (x > 1 && x < 9) { return 2; }\n    return 1;\n  }\n}\n",
            'util.js' => "export function plain(a) {\n  return a;\n}\n",
        ], ['ts', 'js']);

        $report = $container->analyzeComplexity()->execute()->toArray();

        // run: 1 + if + && = 3; plain: 1
        self::assertSame(3, $report['maxComplexity']);
        self::assertSame(1, $report['minComplexity']);
        self::assertSame([], $report['notComputed']);
    }

    public function test_python_branches_are_counted(): void
    {
        $container = $this->project([
            'flow.py' => <<<'PY'
def process(items, flag):
    """Docstring mentioning if and for."""
    total = 0
    for item in items:
        if item > 0 and flag:
            total += item
    try:
        value = int("if not")
    except ValueError:
        value = 0
    return total, value


def plain(a):
    return a
PY,
        ]);

        $report = $container->analyzeComplexity()->execute()->toArray();

        // process: 1 + for + if + and + except = 5; plain: 1
        self::assertSame(5, $report['maxComplexity']);
        self::assertSame(1, $report['minComplexity']);
        self::assertSame([], $report['notComputed']);
    }

    public function test_missing_return_type_is_info_outside_the_default_total(): void
    {
        $this->project(['tool.py' => self::PYTHON_SCRIPT]);

        $report = $this->bugsReport([]);

        self::assertSame(0, $report['totalBugs']);
        self::assertSame(2, $report['bySeverity']['INFO']);
        self::assertSame([], $report['bugs']);
        self::assertSame(2, $report['infoOmitted']);

        $withInfo = $this->bugsReport(['--include-info']);
        self::assertSame(0, $withInfo['totalBugs']);
        self::assertCount(2, $withInfo['bugs']);
        self::assertSame('INFO', $withInfo['bugs'][0]['severity']);

        $byType = $this->bugsReport(['--type=python_missing_return_type']);
        self::assertCount(2, $byType['bugs']);
    }

    /** @param string[] $args */
    private function bugsReport(array $args): array
    {
        $payload = null;
        $io = $this->createMock(ConsoleIO::class);
        $io->expects(self::once())->method('json')->willReturnCallback(function (array $data) use (&$payload): void {
            $payload = $data;
        });

        (new BugsCommand($io))->handle(array_merge(['engine', 'bugs', $this->root], $args));

        self::assertIsArray($payload, 'bugs must print JSON by default');

        return $payload;
    }
}
