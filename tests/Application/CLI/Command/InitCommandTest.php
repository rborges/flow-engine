<?php

namespace Tests\Application\CLI\Command;

use FlowEngine\Application\CLI\Command\InitCommand;
use FlowEngine\Bootstrap\Container;
use FlowEngine\Console\ConsoleIO;
use FlowEngine\Infrastructure\Config\BundledLibraryDetector;
use PHPUnit\Framework\TestCase;

final class InitCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/init-command-test-' . uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function test_generates_flutter_config_for_pubspec_projects(): void
    {
        file_put_contents($this->tempDir . '/pubspec.yaml', "name: the_singer\n");
        mkdir($this->tempDir . '/backend/app', 0777, true);

        $io = $this->createMock(ConsoleIO::class);
        $io->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $payload): bool {
                return ($payload['status'] ?? null) === 'ok'
                    && str_ends_with((string) ($payload['path'] ?? ''), 'flow-engine.json');
            }));

        $command = new InitCommand($io, new BundledLibraryDetector());
        $command->handle(['bin/engine.php', 'init', $this->tempDir]);

        $decoded = json_decode((string) file_get_contents($this->tempDir . '/flow-engine.json'), true);

        self::assertSame('flutter', $decoded['context']['type']);
        self::assertContains('lib', $decoded['scan']['include']);
        self::assertContains('backend/app', $decoded['scan']['include']);
        self::assertContains('dart', $decoded['scan']['extensions']);
        self::assertContains('py', $decoded['scan']['extensions']);
    }

    public function test_php_project_with_package_json_without_frontend_sources_stays_php(): void
    {
        $this->write('composer.json', '{}');
        $this->write('app/Service.php', "<?php\nclass Service {}\n");
        $this->write('package.json', '{}');

        $config = $this->init();

        self::assertSame([
            'version' => '1.0',
            'context' => ['type' => 'composer', 'autoload' => null],
            'scan' => ['include' => ['app'], 'exclude' => ['build', 'coverage', 'dist', 'node_modules', 'tests', 'vendor'], 'extensions' => ['php']],
        ], $config);
    }

    public function test_php_only_project_keeps_previous_config(): void
    {
        $this->write('composer.json', '{}');
        $this->write('src/Service.php', "<?php\nclass Service {}\n");

        self::assertSame([
            'version' => '1.0',
            'context' => ['type' => 'composer', 'autoload' => null],
            'scan' => ['include' => ['src'], 'exclude' => ['tests', 'vendor'], 'extensions' => ['php']],
        ], $this->init());
    }

    public function test_legacy_php_project_with_config_folder_and_code_elsewhere_scans_the_root(): void
    {
        $this->write('composer.json', '{"require":{"php":">=8"}}');
        $this->write('index.php', "<?php\nrequire 'lib/A.php';\n");
        $this->write('lib/A.php', "<?php\nclass A { public function run() {} }\n");
        $this->write('includes/f.php', "<?php\nfunction helper() {}\n");
        $this->write('config/app.php', "<?php\nreturn ['name' => 'x'];\n");

        $config = $this->init();

        self::assertSame(['.'], $config['scan']['include']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_routes_and_config_complement_a_composer_or_application_root(): void
    {
        $this->write('composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        $this->write('src/Service.php', "<?php\nnamespace App;\nclass Service {}\n");
        $this->write('routes/web.php', "<?php\n");
        $this->write('config/app.php', "<?php\nreturn [];\n");

        self::assertSame(['src', 'routes', 'config'], $this->init()['scan']['include']);
    }

    public function test_routes_and_config_complement_the_app_folder(): void
    {
        $this->write('composer.json', '{}');
        $this->write('app/Service.php', "<?php\nclass Service {}\n");
        $this->write('routes/web.php', "<?php\n");
        $this->write('config/app.php', "<?php\nreturn [];\n");

        self::assertSame(['app', 'routes', 'config'], $this->init()['scan']['include']);
    }

    public function test_python_project_gets_python_config_that_analyzes(): void
    {
        $this->write('requirements.txt', "requests\n");
        $this->write('src/orders.py', "def create_order(total):\n    return total\n");

        $config = $this->init();

        self::assertSame('python', $config['context']['type']);
        self::assertSame(['src'], $config['scan']['include']);
        self::assertSame(['py'], $config['scan']['extensions']);
        foreach (['venv', '.venv', '__pycache__', 'tests'] as $dir) {
            self::assertContains($dir, $config['scan']['exclude']);
        }
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_python_without_manifest_gets_python_config_that_analyzes(): void
    {
        $this->write('main.py', "def run():\n    return 1\n");
        $this->write('tools/job.py', "def job():\n    return 1\n");

        $config = $this->init();

        self::assertSame('python', $config['context']['type']);
        self::assertSame(['py'], $config['scan']['extensions']);
        self::assertSame(['.'], $config['scan']['include']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_javascript_without_manifest_gets_typescript_config(): void
    {
        $this->write('index.js', "function run() { return 1; }\n");

        $config = $this->init();

        self::assertSame('typescript', $config['context']['type']);
        self::assertSame(['js'], $config['scan']['extensions']);
    }

    public function test_without_manifest_the_most_common_language_is_the_type_and_the_other_is_kept(): void
    {
        $this->write('a.py', "def a():\n    return 1\n");
        $this->write('b.py', "def b():\n    return 1\n");
        $this->write('page.js', "function page() { return 1; }\n");
        foreach (['one', 'two', 'three'] as $name) {
            $this->write("node_modules/lib/{$name}.js", "function {$name}() {}\n");
            $this->write("public/{$name}.js", "function {$name}() {}\n");
        }

        $config = $this->init();

        self::assertSame('python', $config['context']['type']);
        self::assertEqualsCanonicalizing(['py', 'js'], $config['scan']['extensions']);
    }

    public function test_legacy_php_without_composer_json_stays_php_even_with_more_javascript(): void
    {
        $this->write('index.php', "<?php\nfunction home() {}\n");
        $this->write('js/a.js', "function a() {}\n");
        $this->write('js/b.js', "function b() {}\n");

        $config = $this->init();

        self::assertSame('composer', $config['context']['type']);
        self::assertSame(['php'], $config['scan']['extensions']);
    }

    public function test_legacy_php_only_in_the_public_folder_stays_php(): void
    {
        $this->write('public/index.php', "<?php\nfunction home() {}\n");
        $this->write('assets/app.js', "function app() {}\n");

        self::assertSame('composer', $this->init()['context']['type']);
    }

    public function test_bundled_php_library_does_not_make_a_python_project_php(): void
    {
        $this->write('main.py', "def run():\n    return 1\n");
        $this->write('lib/fpdf/fpdf.php', "<?php\nclass FPDF {}\n");

        $config = $this->init();

        self::assertContains('lib/fpdf', $config['scan']['exclude']);
        self::assertSame('python', $config['context']['type']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_empty_folder_keeps_the_php_template(): void
    {
        $config = $this->init();

        self::assertSame('composer', $config['context']['type']);
        self::assertSame(['php'], $config['scan']['extensions']);
    }

    public function test_python_package_outside_conventional_roots_scans_the_root(): void
    {
        $this->write('pyproject.toml', "[project]\nname = 'shop'\n");
        $this->write('shop/orders.py', "def create_order(total):\n    return total\n");

        $config = $this->init();

        self::assertSame(['shop'], $config['scan']['include']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_monorepo_with_markers_only_in_subfolders(): void
    {
        $this->write('backend/requirements.txt', "flask\n");
        $this->write('backend/api.py', "def handler():\n    return 1\n");
        $this->write('frontend/package.json', '{}');
        $this->write('frontend/src/main.ts', "export function main() {\n  return 1;\n}\n");

        $config = $this->init();

        self::assertSame('typescript', $config['context']['type']);
        self::assertSame(['frontend', 'backend'], $config['scan']['include']);
        self::assertSame(['ts', 'py'], $config['scan']['extensions']);
        self::assertNotContains('frontend', $config['scan']['exclude']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_laravel_with_inertia_frontend_scans_resources_js(): void
    {
        $this->write('artisan', "<?php\n");
        $this->write('composer.json', '{}');
        $this->write('package.json', '{}');
        $this->write('tsconfig.json', '{}');
        $this->write('app/Http/Controller.php', "<?php\nclass Controller {}\n");
        $this->write('resources/js/app.tsx', "export function App() {\n  return null;\n}\n");
        $this->write('public/build/app.js', "var x = 1;\n");

        $config = $this->init();

        self::assertSame('composer', $config['context']['type']);
        self::assertSame(['app', 'resources/js'], $config['scan']['include']);
        self::assertSame(['php', 'tsx'], $config['scan']['extensions']);
    }

    public function test_composer_with_python_package_in_named_folder_keeps_python(): void
    {
        $this->write('composer.json', '{}');
        $this->write('requirements.txt', "requests\n");
        $this->write('src/A.php', "<?php\nclass A {}\n");
        $this->write('mypkg/m.py', "def run():\n    return 1\n");

        $config = $this->init();

        self::assertSame(['src', 'mypkg'], $config['scan']['include']);
        self::assertSame(['php', 'py'], $config['scan']['extensions']);
    }

    public function test_nextjs_layout_includes_every_source_folder(): void
    {
        $this->write('package.json', '{}');
        $this->write('app/page.tsx', "export default function Page() {\n  return null;\n}\n");
        $this->write('components/button.tsx', "export function Button() {\n  return null;\n}\n");
        $this->write('lib/api.ts', "export function load() {\n  return 1;\n}\n");
        $this->write('node_modules/react/index.js', "module.exports = {};\n");

        $config = $this->init();

        self::assertSame(['app', 'components', 'lib'], $config['scan']['include']);
        self::assertSame(['ts', 'tsx'], $config['scan']['extensions']);
    }

    public function test_typescript_project_gets_typescript_config_that_analyzes(): void
    {
        $this->write('tsconfig.json', '{}');
        $this->write('src/user.service.ts', "export class UserService {\n  getUser(id: string) {\n    return id;\n  }\n}\n");
        $this->write('src/app.tsx', "export function App() {\n  return null;\n}\n");

        $config = $this->init();

        self::assertSame('typescript', $config['context']['type']);
        self::assertSame(['src'], $config['scan']['include']);
        self::assertSame(['ts', 'tsx'], $config['scan']['extensions']);
        foreach (['node_modules', 'dist', 'build', 'coverage'] as $dir) {
            self::assertContains($dir, $config['scan']['exclude']);
        }
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_go_project_gets_go_config_that_analyzes(): void
    {
        $this->write('go.mod', "module example.com/shop\n\ngo 1.22\n");
        $this->write('cmd/shop/main.go', "package main\n\nfunc main() {\n}\n");
        $this->write('internal/billing/billing.go', "package billing\n\nfunc Charge() {\n}\n");

        $config = $this->init();

        self::assertSame('go', $config['context']['type']);
        self::assertSame(['go'], $config['scan']['extensions']);
        self::assertContains('vendor', $config['scan']['exclude']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_dart_package_in_a_subfolder_gets_dart_context(): void
    {
        $this->write('tool/pubspec.yaml', "name: tool\n");
        $this->write('tool/lib/tool.dart', "class Tool {\n  void run() {}\n}\n");

        $config = $this->init();

        self::assertSame('dart', $config['context']['type']);
        self::assertSame(['dart'], $config['scan']['extensions']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_javascript_project_lists_only_present_extensions(): void
    {
        $this->write('package.json', '{}');
        $this->write('server/index.js', "function start() {\n  return 1;\n}\n");

        $config = $this->init();

        self::assertSame('typescript', $config['context']['type']);
        self::assertSame(['server'], $config['scan']['include']);
        self::assertSame(['js'], $config['scan']['extensions']);
        self::assertGreaterThan(0, $this->nodeCount());
    }

    public function test_mixed_project_unions_extensions_and_prefers_typescript_type(): void
    {
        $this->write('package.json', '{}');
        $this->write('requirements.txt', "flask\n");
        $this->write('src/index.ts', "export function main() {\n  return 1;\n}\n");
        $this->write('app/api.py', "def handler():\n    return 1\n");

        $config = $this->init();

        self::assertSame('typescript', $config['context']['type']);
        self::assertSame(['src', 'app'], $config['scan']['include']);
        self::assertSame(['ts', 'py'], $config['scan']['extensions']);
    }

    public function test_laravel_with_frontend_unions_found_extensions(): void
    {
        $this->write('artisan', "<?php\n");
        $this->write('composer.json', '{}');
        $this->write('package.json', '{}');
        $this->write('app/Http/Controller.php', "<?php\nclass Controller {}\n");
        $this->write('src/main.ts', "export const x = 1;\n");

        $config = $this->init();

        self::assertSame('composer', $config['context']['type']);
        self::assertSame(['app', 'src'], $config['scan']['include']);
        self::assertSame(['php', 'ts'], $config['scan']['extensions']);
    }

    public function test_scan_include_follows_psr4_roots_of_composer_json(): void
    {
        $this->write('composer.json', json_encode(['autoload' => ['psr-4' => [
            'App\\' => 'src/',
            'Legacy\\' => ['application/legacy/', './application/'],
            'Gone\\' => 'missing/',
            'Vendored\\' => 'vendor/acme/lib/',
        ]]]));
        $this->write('src/Service.php', "<?php\nclass Service {}\n");
        $this->write('application/legacy/Old.php', "<?php\nclass Old {}\n");
        $this->write('application/Boot.php', "<?php\nclass Boot {}\n");

        $config = $this->init();

        // psr-4 in declaration order; application/legacy sits inside application and is dropped;
        // missing and vendor roots never appear.
        self::assertSame(['src', 'application'], $config['scan']['include']);
        self::assertSame(['php'], $config['scan']['extensions']);
    }

    public function test_scan_include_adds_classmap_directories_and_framework_folders_with_php(): void
    {
        $this->write('composer.json', json_encode(['autoload' => [
            'psr-4' => ['App\\' => 'app/'],
            'classmap' => ['database/seeders', 'database/factories', 'lib/not-there'],
        ]]));
        $this->write('app/Model.php', "<?php\nclass Model {}\n");
        $this->write('database/seeders/S.php', "<?php\nclass S {}\n");
        $this->write('database/factories/F.php', "<?php\nclass F {}\n");
        $this->write('routes/web.php', "<?php\nRoute::get('/', fn() => 1);\n");
        $this->write('config/app.php', "<?php\nreturn [];\n");
        $this->write('application/readme.txt', 'no php here');

        $config = $this->init();

        self::assertSame(['app', 'database/seeders', 'database/factories', 'routes', 'config'], $config['scan']['include']);
    }

    public function test_scan_include_without_composer_roots_keeps_framework_folder_or_src_fallback(): void
    {
        $this->write('composer.json', '{}');
        $this->write('application/controllers/Home.php', "<?php\nclass Home {}\n");

        self::assertSame(['application'], $this->init()['scan']['include']);
    }

    public function test_scan_include_of_a_psr4_root_at_the_project_root_collapses_to_dot(): void
    {
        $this->write('composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => '']]]));
        $this->write('Service.php', "<?php\nclass Service {}\n");
        $this->write('app/Other.php', "<?php\nclass Other {}\n");

        self::assertSame(['.'], $this->init()['scan']['include']);
    }

    public function test_generated_config_leaves_no_psr4_root_outside_the_scan(): void
    {
        $this->write('composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/', 'Legacy\\' => 'application/']]]));
        $this->write('src/Service.php', "<?php\nnamespace App;\nclass Service {}\n");
        $this->write('application/Old.php', "<?php\nnamespace Legacy;\nclass Old { public function run(): void {} }\n");
        $this->init();

        $container = new Container($this->tempDir, useCache: false);
        $container->analyzeProject()->execute();

        self::assertNotNull($container->getFlow()->node('Legacy\\Old::run'), 'the psr-4 root outside src must be scanned');
        self::assertSame([], array_values(array_filter(
            $container->analysisWarnings(),
            static fn(string $warning): bool => str_contains($warning, 'composer.json maps namespace')
        )));
    }

    public function test_flow_map_style_warning_when_include_leaves_a_psr4_root_out(): void
    {
        $this->write('composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/', 'Legacy\\' => 'application/']]]));
        $this->write('flow-engine.json', json_encode([
            'version' => '1.0',
            'context' => ['type' => 'composer', 'autoload' => null],
            'scan' => ['include' => ['src'], 'exclude' => ['vendor'], 'extensions' => ['php']],
        ]));
        $this->write('src/Service.php', "<?php\nnamespace App;\nclass Service { public function run(): void {} }\n");
        $this->write('application/Old.php', "<?php\nnamespace Legacy;\nclass Old {}\n");

        $container = new Container($this->tempDir, useCache: false);
        $container->analyzeProject()->execute();

        $warnings = array_values(array_filter(
            $container->analysisWarnings(),
            static fn(string $warning): bool => str_contains($warning, 'composer.json maps namespace')
        ));
        self::assertCount(1, $warnings);
        self::assertStringContainsString("'application'", $warnings[0]);
    }

    public function test_psr4_root_spelled_with_other_case_is_not_scanned_twice(): void
    {
        // Windows: `App/` finds the folder `app/`, which also enters as the Laravel folder.
        $this->write('composer.json', '{"autoload": {"psr-4": {"App\\\\": "App/"}}}');
        $this->write('app/Service.php', "<?php\nclass Service {}\n");

        self::assertSame(['app'], $this->init()['scan']['include']);
    }

    /**
     * @return array<string, mixed>
     */
    private function init(): array
    {
        $io = $this->createStub(ConsoleIO::class);
        (new InitCommand($io, new BundledLibraryDetector()))->handle(['bin/engine.php', 'init', $this->tempDir]);

        return json_decode((string) file_get_contents($this->tempDir . '/flow-engine.json'), true);
    }

    private function nodeCount(): int
    {
        $container = new Container($this->tempDir, useCache: false);
        $container->analyzeProject()->execute();

        return count($container->getFlow()->nodes());
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->tempDir . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }

        rmdir($dir);
    }
}
