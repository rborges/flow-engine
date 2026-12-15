<?php

namespace Tests\Infrastructure\BugDetection;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Infrastructure\BugDetection\PhpBugScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Since PHP 8.0 a cURL handle is an object freed by the engine and `curl_close()` does nothing. */
final class CurlHandleLeakTest extends TestCase
{
    private const CURL = '$h = curl_init(); return curl_exec($h);';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/curl-leak-' . uniqid();
        mkdir($this->root . '/www/src', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['/flow-engine.json', '/www/src/Client.php', '/www/composer.json', '/composer.json'] as $file) {
            @unlink($this->root . $file);
        }
        rmdir($this->root . '/www/src');
        rmdir($this->root . '/www');
        rmdir($this->root);
    }

    /** @return array<string, array{string, bool}> */
    public static function constraints(): array
    {
        return [
            '8.x' => ['^8.1', false],
            '8 or more' => ['>=8.0', false],
            'space after the operator' => ['>= 8.0 < 9', false],
            'wildcard' => ['8.*', false],
            'range' => ['8.0 - 8.3', false],
            'range from 7' => ['7.4 - 8.3', true],
            'only 8 alternatives' => ['~8.1.0 || ~8.2.0', false],
            '7.4' => ['^7.4', true],
            '7.4 or 8' => ['^7.4|^8.0', true],
            '7.4 or more' => ['>=7.4', true],
            'below 8' => ['<8.0', true],
            'not 8.0' => ['>=7.4 !=8.0.1', true],
            'any' => ['*', true],
        ];
    }

    #[DataProvider('constraints')]
    public function test_curl_handle_is_a_leak_only_when_php_7_is_allowed(string $php, bool $leak): void
    {
        $this->composer('', ['require' => ['php' => $php]]);

        self::assertSame($leak, $this->leaks(self::CURL));
    }

    public function test_without_a_php_requirement_the_handle_is_still_reported(): void
    {
        self::assertTrue($this->leaks(self::CURL), 'no composer.json');

        $this->composer('', ['name' => 'acme/app']);
        self::assertTrue($this->leaks(self::CURL), 'no require.php');

        file_put_contents($this->root . '/composer.json', '{broken');
        self::assertTrue($this->leaks(self::CURL), 'invalid composer.json');
    }

    public function test_the_nearest_composer_json_decides(): void
    {
        $this->composer('', ['require' => ['php' => '^7.4']]);
        $this->composer('/www', ['require' => ['php' => '^8.2']]);

        self::assertFalse($this->leaks(self::CURL));
    }

    public function test_a_composer_json_above_the_project_is_not_read(): void
    {
        $this->composer('', ['require' => ['php' => '^8.2']]);

        self::assertTrue($this->leaks(self::CURL, $this->root . '/www'));
    }

    public function test_fopen_is_reported_in_php_8_even_next_to_a_curl_close(): void
    {
        $this->composer('', ['require' => ['php' => '^8.2']]);

        self::assertTrue($this->leaks('$f = fopen("x", "r"); $h = curl_init(); curl_close($h); return fgets($f);'));
    }

    public function test_the_bugs_command_scanners_read_the_project_requirement(): void
    {
        $this->leaks(self::CURL);
        file_put_contents($this->root . '/flow-engine.json', '{"version":"1.0","context":{"type":"composer"},"scan":{"include":["www"],"exclude":[],"extensions":["php"]}}');

        $types = function (): array {
            $scanners = (new Container($this->root, useCache: false))->bugScanners();

            return array_column(array_merge(...array_map(static fn($scanner): array => $scanner->scan(), $scanners)), 'type');
        };

        $this->composer('', ['require' => ['php' => '^7.4']]);
        self::assertContains('resource_leak', $types());

        $this->composer('', ['require' => ['php' => '^8.1']]);
        self::assertNotContains('resource_leak', $types());
    }

    /** @param array<string, mixed> $data */
    private function composer(string $dir, array $data): void
    {
        file_put_contents($this->root . $dir . '/composer.json', json_encode($data));
    }

    private function leaks(string $body, ?string $projectRoot = null): bool
    {
        $file = $this->root . '/www/src/Client.php';
        file_put_contents($file, "<?php\nnamespace App;\nclass Client {\n    public function get(): string { {$body} }\n}\n");
        $findings = (new PhpBugScanner([$file], $projectRoot ?? $this->root))->scan();

        return in_array('resource_leak', array_column($findings, 'type'), true);
    }
}
