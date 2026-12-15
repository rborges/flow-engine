<?php

namespace Tests\Application\CLI;

use FlowEngine\Bootstrap\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A project without flow-engine.json is analyzed with the configuration `init` would create, and the output says so. */
final class ScanWithoutConfigCliTest extends TestCase
{
    private const NOTE = 'flow-engine.json not found: using the configuration `init` would create';

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cli-no-config-' . uniqid();
        mkdir($this->tmp . '/project', 0777, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tmp);
    }

    /** @return array<string, array{array<string, string>, string[]}> */
    public static function projects(): array
    {
        return [
            'python without src' => [['app/main.py' => "def run():\n    return 1\n", 'robot.py' => "def go():\n    return 1\n"], ['go', 'run']],
            'python with src' => [['src/main.py' => "def run():\n    return 1\n"], ['run']],
            'typescript without src' => [['package.json' => '{}', 'lib/a.ts' => "export function load() {\n  return 1;\n}\n"], ['load']],
            'php without src' => [['tool.php' => "<?php\nfunction tool() {}\n"], ['tool']],
            'php with src' => [['src/A.php' => "<?php\nclass A { public function run() {} }\n"], ['run']],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param string[] $methods
     */
    #[DataProvider('projects')]
    public function test_the_code_is_found_and_the_output_says_which_configuration_was_used(array $files, array $methods): void
    {
        $this->write($files);

        $payload = $this->nodes();

        $found = array_values(array_unique(array_column($payload['nodes'], 'method')));
        sort($found);
        $this->assertSame($methods, array_values(array_intersect($found, $methods)));
        $this->assertStringContainsString(self::NOTE, implode("\n", $payload['warnings'] ?? []));
        $this->assertFileDoesNotExist($this->tmp . '/project/flow-engine.json');
    }

    public function test_the_result_is_the_same_after_init(): void
    {
        $this->write(['app/main.py' => "def run():\n    return 1\n", 'tests/test_a.py' => "def test_a():\n    pass\n", 'node_modules/x/i.js' => "function x() {}\n", 'web/a.ts' => "export function load() {\n  return 1;\n}\n"]);

        $before = $this->nodes();
        $this->cli(['init', $this->tmp . '/project']);
        $after = $this->nodes();

        $this->assertNotSame([], $after['nodes']);
        $this->assertSame($after['nodes'], $before['nodes']);
        $this->assertArrayNotHasKey('warnings', $after);
    }

    public function test_a_change_of_the_generated_configuration_does_not_reuse_the_old_message(): void
    {
        $this->write(['notes.md' => '# no code']);
        $this->assertStringContainsString('scan.extensions: php', implode("\n", $this->nodes()['warnings']));

        $this->write(['package.json' => '{}']);

        $this->assertStringNotContainsString('scan.extensions: php', implode("\n", $this->nodes()['warnings']));
    }

    public function test_a_project_with_a_configuration_does_not_change(): void
    {
        $this->write(['flow-engine.json' => '{"version": "1.0", "context": {"type": "python"}, "scan": {"include": ["src"]}}', 'app/main.py' => "def run():\n    return 1\n"]);

        $payload = $this->nodes();

        $this->assertSame([], $payload['nodes']);
        $this->assertStringNotContainsString(self::NOTE, implode("\n", $payload['warnings'] ?? []));
    }

    public function test_the_resolution_says_that_there_is_no_file(): void
    {
        $this->write(['app/main.py' => "def run():\n    return 1\n"]);

        $resolution = (new Container($this->tmp . '/project', useCache: false))->configResolution();

        $this->assertSame(['inferred_read_only', false, 'python', ['app'], ['py']], [$resolution->mode, $resolution->hasConfigFile, $resolution->detectedContext, $resolution->includePaths, $resolution->extensions]);
    }

    /** @param array<string, string> $files */
    private function write(array $files): void
    {
        foreach ($files as $path => $content) {
            $file = $this->tmp . '/project/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, $content);
        }
    }

    /** @return array<string, mixed> */
    private function nodes(): array
    {
        return json_decode($this->cli(['nodes', $this->tmp . '/project']), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param string[] $args */
    private function cli(array $args): string
    {
        $engine = (string) realpath(__DIR__ . '/../../../bin/engine.php');
        $process = proc_open(
            [PHP_BINARY, $engine, ...$args],
            [1 => ['pipe', 'w'], 2 => ['file', $this->tmp . '/stderr.txt', 'w']],
            $pipes,
            dirname($engine),
            array_merge(getenv(), ['FLOW_ENGINE_STATE_DIR' => $this->tmp . '/state'])
        );
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $this->assertSame(0, proc_close($process), (string) file_get_contents($this->tmp . '/stderr.txt'));

        return $stdout;
    }
}
