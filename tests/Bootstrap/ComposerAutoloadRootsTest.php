<?php

namespace Tests\Bootstrap;

use FlowEngine\Bootstrap\ComposerAutoloadRoots;
use PHPUnit\Framework\TestCase;

final class ComposerAutoloadRootsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/composer-roots-' . uniqid('', true);
        mkdir($this->dir . '/app', 0777, true);
        mkdir($this->dir . '/node_modules/pkg/src', 0777, true);
        mkdir($this->dir . '/lib', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['node_modules/pkg/src', 'node_modules/pkg', 'node_modules', 'app', 'lib'] as $sub) {
            @rmdir($this->dir . '/' . $sub);
        }
        @unlink($this->dir . '/composer.json');
        @rmdir($this->dir);
    }

    public function test_root_spelled_with_other_case_uses_the_folder_spelling(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Sistema de arquivos sensível a caixa: `App/` não existe.');
        }

        $this->composer(['App\\' => 'App/']);

        self::assertSame(['app' => 'App\\'], (new ComposerAutoloadRoots())->psr4($this->dir));
        self::assertSame([], (new ComposerAutoloadRoots())->psr4OutsideScan($this->dir, ['app'], []));
        self::assertSame([], (new ComposerAutoloadRoots())->psr4OutsideScan($this->dir, ['APP'], []));
    }

    public function test_root_under_a_scanner_default_ignored_dir_is_outside_the_scan(): void
    {
        $this->composer(['Pkg\\' => 'node_modules/pkg/src/', 'Lib\\' => 'lib/']);

        self::assertSame(
            ['node_modules/pkg/src' => 'Pkg\\'],
            (new ComposerAutoloadRoots())->psr4OutsideScan($this->dir, ['.'], [])
        );
    }

    /**
     * @param array<string, string> $psr4
     */
    private function composer(array $psr4): void
    {
        file_put_contents($this->dir . '/composer.json', json_encode(['autoload' => ['psr-4' => $psr4]]));
    }
}
