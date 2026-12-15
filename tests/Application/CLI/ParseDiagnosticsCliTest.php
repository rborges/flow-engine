<?php

namespace Tests\Application\CLI;

use PHPUnit\Framework\TestCase;

/**
 * T45: a CLI mostra o que o parser viu e não modelou, e avisa quando a análise sai vazia.
 */
final class ParseDiagnosticsCliTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cli-parse-diagnostics-' . uniqid();
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    public function test_nodes_in_a_python_directory_with_a_php_configuration_warns_instead_of_returning_a_bare_empty_list(): void
    {
        $project = $this->tmp . '/python-no-markers';
        mkdir($project, 0777, true);
        file_put_contents($project . '/tool.py', "def run():\n    return 1\n");
        file_put_contents($project . '/flow-engine.json', '{"version": "1.0", "context": {"type": "composer"}, "scan": {"include": ["src"], "extensions": ["php"]}}');

        [$code, $stdout] = $this->runCli(['nodes', $project]);

        $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $code);
        $this->assertSame([], $payload['nodes']);
        $this->assertNotEmpty($payload['warnings'] ?? [], 'a silent {"nodes": []} is the bug');
        $this->assertStringContainsString('0 nodes from 1 source files', $payload['warnings'][0]);
        $this->assertStringContainsString('context.type/scan.include', str_replace('\/', '/', $payload['warnings'][0]));
    }

    public function test_architecture_gate_with_nothing_analyzed_flushes_warnings_and_points_at_the_scan_scope(): void
    {
        $project = $this->tmp . '/gate-python-no-markers';
        mkdir($project, 0777, true);
        file_put_contents($project . '/tool.py', "def run():\n    return 1\n");
        file_put_contents($project . '/flow-engine.json', '{"version": "1.0", "context": {"type": "composer"}, "scan": {"include": ["src"], "extensions": ["php"]}}');

        foreach (['markdown', 'json'] as $format) {
            [$code, $stdout, $stderr] = $this->runCli(['architecture-gate', $project, '--format=' . $format]);

            $this->assertSame(1, $code, $format);
            // JSON carries the warnings itself; markdown has no field, so they must reach stderr
            // even though the gate leaves through exit(1).
            $this->assertStringContainsString('0 nodes from 1 source files', $format === 'json' ? $stdout : $stderr, $format . ': exit(1) must not skip the warnings');
            if ($format === 'markdown') {
                $this->assertStringContainsString('WARNING:', $stderr);
            }
            $this->assertStringContainsString('NOT EVALUATED', $stderr . $stdout, $format);
            $this->assertStringContainsString('context.type/scan.include', $stderr . $stdout, $format);
            $this->assertStringNotContainsString('Configure architecture.layers', $stderr . $stdout, $format);
        }
    }

    public function test_typescript_anonymous_default_class_shows_up_in_analyze_and_nodes_diagnostics(): void
    {
        $project = $this->project('typescript', 'a.ts', "export default class {\n  bar() { return 1; }\n}\nexport function ok() {}\n");

        foreach (['analyze', 'nodes'] as $command) {
            [, $stdout] = $this->runCli([$command, $project]);

            $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(1, $payload['parseDiagnostics']['total'], $command);
            $this->assertSame(
                ['file' => 'src/a.ts', 'line' => 1, 'text' => 'export default class {'],
                $payload['parseDiagnostics']['items'][0],
                $command,
            );
        }
    }

    public function test_python_diagnostics_survive_the_flow_cache_and_are_capped_at_twenty_items(): void
    {
        $source = '';
        for ($i = 1; $i <= 25; $i++) {
            $source .= "def generic_{$i}[T](x: T) -> T:\n    return x\n";
        }
        $project = $this->project('python', 'many.py', $source);

        // Primeira corrida analisa; a segunda lê o cache e precisa devolver o mesmo diagnóstico.
        [, $first] = $this->runCli(['analyze', $project]);
        [, $second] = $this->runCli(['analyze', $project]);

        foreach ([$first, $second] as $stdout) {
            $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(25, $payload['parseDiagnostics']['total']);
            $this->assertCount(20, $payload['parseDiagnostics']['items']);
            $this->assertSame('def generic_1[T](x: T) -> T:', $payload['parseDiagnostics']['items'][0]['text']);
        }
    }

    public function test_a_fully_modeled_project_reports_an_explicit_zero(): void
    {
        $project = $this->project('python', 'ok.py', "def fine():\n    return 1\n");

        [, $stdout] = $this->runCli(['analyze', $project]);

        $payload = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['total' => 0, 'items' => []], $payload['parseDiagnostics']);
    }

    private function project(string $type, string $file, string $source): string
    {
        $project = $this->tmp . '/' . $type . '-' . uniqid();
        mkdir($project . '/src', 0777, true);
        file_put_contents(
            $project . '/flow-engine.json',
            json_encode(['version' => '1.0', 'context' => ['type' => $type], 'scan' => ['include' => ['src']]])
        );
        file_put_contents($project . '/src/' . $file, $source);

        return $project;
    }

    /**
     * @param array<int, string> $args
     * @return array{0:int,1:string,2:string}
     */
    private function runCli(array $args): array
    {
        $engine = realpath(__DIR__ . '/../../../bin/engine.php');
        $this->assertNotFalse($engine);

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($engine) . ' '
            . implode(' ', array_map('escapeshellarg', $args));

        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname($engine),
            array_merge(getenv(), ['FLOW_ENGINE_STATE_DIR' => $this->tmp . '/state']),
        );
        $this->assertIsResource($process);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
