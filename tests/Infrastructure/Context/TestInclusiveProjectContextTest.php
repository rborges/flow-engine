<?php

namespace Tests\Infrastructure\Context;

use FlowEngine\Domain\Contracts\ProjectContext;
use FlowEngine\Infrastructure\Context\TestInclusiveProjectContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TestInclusiveProjectContextTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-test-inclusive-' . uniqid('', true);
        mkdir($this->root . '/tests', 0777, true);
        mkdir($this->root . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        rmdir($this->root . '/tests');
        rmdir($this->root . '/src');
        rmdir($this->root);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function wholeRootIncludes(): iterable
    {
        yield 'dot' => [['.']];
        yield 'dot slash' => [['./']];
        yield 'dot backslash' => [['.\\']];
    }

    /** @param list<string> $includes */
    #[DataProvider('wholeRootIncludes')]
    public function test_an_include_of_the_whole_root_gets_no_test_folder_on_top(array $includes): void
    {
        $context = new TestInclusiveProjectContext($this->production($includes));

        $this->assertSame($includes, $context->includePaths());
    }

    public function test_a_test_folder_already_included_in_another_spelling_is_not_added_again(): void
    {
        $context = new TestInclusiveProjectContext($this->production(['src', './tests/']));

        $this->assertSame(['src', './tests/'], $context->includePaths());
    }

    public function test_the_test_folder_is_added_to_a_narrower_include(): void
    {
        $context = new TestInclusiveProjectContext($this->production(['src']));

        $this->assertSame(['src', 'tests'], $context->includePaths());
    }

    /** @param list<string> $includes */
    private function production(array $includes): ProjectContext
    {
        $root = $this->root;

        return new class ($root, $includes) implements ProjectContext {
            /** @param list<string> $includes */
            public function __construct(private string $root, private array $includes)
            {
            }

            public function boot(): void
            {
            }

            public function rootPath(): string
            {
                return $this->root;
            }

            public function includePaths(): array
            {
                return $this->includes;
            }

            public function ignoredPaths(): array
            {
                return [];
            }

            public function extensions(): array
            {
                return ['php'];
            }
        };
    }
}
