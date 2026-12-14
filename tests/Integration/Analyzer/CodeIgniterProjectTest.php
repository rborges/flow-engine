<?php

namespace Tests\Integration\Analyzer;

use FlowEngine\Application\CLI\Command\InitCommand;
use FlowEngine\Application\MCP\McpServer;
use FlowEngine\Bootstrap\Container;
use FlowEngine\Console\ConsoleIO;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Infrastructure\Config\BundledLibraryDetector;
use PHPUnit\Framework\TestCase;

/**
 * CodeIgniter 3 (application/) com src/ PSR-4: init → análise → flow_map.
 */
final class CodeIgniterProjectTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/flow-engine-ci-' . uniqid('', true);
        $this->copy(__DIR__ . '/../../fixtures/codeigniter-project', $this->project);
    }

    protected function tearDown(): void
    {
        $this->remove($this->project);
    }

    public function test_init_scans_application_and_psr4_src_and_loader_calls_reach_the_libraries(): void
    {
        (new InitCommand($this->createStub(ConsoleIO::class), new BundledLibraryDetector()))
            ->handle(['bin/engine.php', 'init', $this->project]);

        $config = json_decode((string) file_get_contents($this->project . '/flow-engine.json'), true);
        // Composer roots first, then the framework folder.
        $this->assertSame(['src', 'application'], $config['scan']['include']);

        $container = new Container($this->project, useCache: false);
        $container->analyzeProject()->execute();
        $flow = $container->getFlow();

        $nodeIds = array_map(static fn($node): string => $node->id(), $flow->nodes());
        $this->assertContains('Acme\Billing\Invoice::total', $nodeIds);

        // Loader convention: inferred edges, kept because the class is a node of the project.
        $this->assertSame(['Admin::report', 'Welcome::index', 'Welcome::notify'], $this->callersOf($flow->edges(), 'Mailer::send'));
        $this->assertSame(['Admin::report', 'Welcome::index'], $this->callersOf($flow->edges(), 'User_model::find'));

        // Biblioteca do core (CI_Email) não é do projeto: nenhuma aresta inventada.
        foreach ($flow->edges() as $edge) {
            if ($edge->from() === 'Welcome::newsletter') {
                $this->assertStringEndsNotWith('::send', $edge->to());
            }
        }
    }

    public function test_flow_map_warns_when_a_psr4_root_is_outside_the_scan(): void
    {
        file_put_contents($this->project . '/flow-engine.json', json_encode([
            'version' => '1.0',
            'context' => ['type' => 'composer'],
            'scan' => ['include' => ['application'], 'exclude' => ['vendor'], 'extensions' => ['php']],
        ]));

        $warnings = $this->flowMapWarnings();

        $this->assertContains(
            "composer.json maps namespace Acme\\ to 'src', which is outside scan.include (application): its classes are missing from the graph. Add 'src' to scan.include in flow-engine.json.",
            $warnings
        );
    }

    public function test_flow_map_does_not_warn_when_psr4_roots_are_scanned(): void
    {
        file_put_contents($this->project . '/flow-engine.json', json_encode([
            'version' => '1.0',
            'context' => ['type' => 'composer'],
            'scan' => ['include' => ['application', 'src'], 'exclude' => ['vendor'], 'extensions' => ['php']],
        ]));

        $this->assertSame([], array_values(array_filter(
            $this->flowMapWarnings(),
            static fn(string $warning): bool => str_contains($warning, 'composer.json maps namespace')
        )));
    }

    /**
     * @return string[]
     */
    private function flowMapWarnings(): array
    {
        $response = (new McpServer())->dispatch([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'flow_map', 'arguments' => ['project' => $this->project]],
        ]);

        $payload = json_decode($response['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);

        return $payload['warnings'];
    }

    /**
     * @param Edge[] $edges
     * @return string[]
     */
    private function callersOf(array $edges, string $target): array
    {
        $callers = [];
        foreach ($edges as $edge) {
            if ($edge->to() === $target && $edge->type() === 'method_call' && $edge->isInferred()) {
                $callers[$edge->from()] = true;
            }
        }
        $callers = array_keys($callers);
        sort($callers);

        return $callers;
    }

    private function copy(string $source, string $target): void
    {
        mkdir($target, 0777, true);
        foreach (scandir($source) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir($source . '/' . $entry)
                ? $this->copy($source . '/' . $entry, $target . '/' . $entry)
                : copy($source . '/' . $entry, $target . '/' . $entry);
        }
    }

    private function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir($dir . '/' . $entry) ? $this->remove($dir . '/' . $entry) : unlink($dir . '/' . $entry);
        }
        rmdir($dir);
    }
}
