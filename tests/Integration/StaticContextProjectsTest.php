<?php

namespace Tests\Integration;

use FlowEngine\Bootstrap\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Go and Dart have parsers, so an explicit `context.type` for them must be accepted and analyze
 * statically, like `python` and `typescript`.
 */
final class StaticContextProjectsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-static-context-' . uniqid('', true);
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

    public function test_go_project_with_explicit_context_analyzes_nodes_and_marks_main_as_entrypoint(): void
    {
        $this->write('flow-engine.json', '{"version":"1.0","context":{"type":"go"},"scan":{"include":["."],"extensions":["go"]}}');
        $this->write('go.mod', "module example.com/shop\n");
        $this->write('main.go', "package main\n\nfunc Greet() {\n}\n\nfunc main() {\n\tGreet()\n}\n");

        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();
        $flow = $container->getFlow();

        self::assertNotNull($flow->node('go:main::Greet'));
        $main = $flow->node('go:main::main');
        self::assertNotNull($main);
        self::assertSame('cli', $main->metadata()['entrypoint_type'] ?? null);
        self::assertSame(['go:main::main'], array_map(
            static fn($edge): string => $edge->from(),
            array_values(array_filter($flow->edges(), static fn($edge): bool => $edge->to() === 'go:main::Greet'))
        ));
    }

    public function test_go_context_defaults_to_the_go_extension(): void
    {
        $this->write('flow-engine.json', '{"version":"1.0","context":{"type":"go"},"scan":{"include":["."]}}');
        $this->write('main.go', "package main\n\nfunc main() {\n}\n");
        $this->write('ignored.php', "<?php\nfunction ignored() {}\n");

        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();

        self::assertNotNull($container->getFlow()->node('go:main::main'));
        self::assertSame(1, count($container->getFlow()->nodes()));
    }

    public function test_dart_project_with_explicit_context_analyzes_nodes(): void
    {
        $this->write('flow-engine.json', '{"version":"1.0","context":{"type":"dart"},"scan":{"include":["lib"]}}');
        $this->write('lib/tool.dart', "class Tool {\n  void run() {}\n}\n");

        $container = new Container($this->root, useCache: false);
        $container->analyzeProject()->execute();

        self::assertGreaterThan(0, count($container->getFlow()->nodes()));
    }

    #[DataProvider('unsupportedContexts')]
    public function test_unknown_context_type_is_still_rejected(string $type): void
    {
        $this->write('flow-engine.json', '{"version":"1.0","context":{"type":"' . $type . '"},"scan":{"include":["."]}}');

        $this->expectException(\Throwable::class);
        new Container($this->root, useCache: false);
    }

    /** @return iterable<string, array{0: string}> */
    public static function unsupportedContexts(): iterable
    {
        yield 'rust' => ['rust'];
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }
}
