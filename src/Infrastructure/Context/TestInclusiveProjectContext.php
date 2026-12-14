<?php

namespace FlowEngine\Infrastructure\Context;

use FlowEngine\Domain\Contracts\ProjectContext;

/**
 * The production scan plus the root test folders (`tests`, `test`), with those names taken out
 * of the ignored paths. Used only to find test callers; the production graph never reads it.
 */
final class TestInclusiveProjectContext implements ProjectContext
{
    public const TEST_ROOTS = ['tests', 'test'];

    public function __construct(
        private ProjectContext $production
    ) {
    }

    public function boot(): void
    {
    }

    public function rootPath(): string
    {
        return $this->production->rootPath();
    }

    public function includePaths(): array
    {
        $includes = $this->production->includePaths();
        $normalized = array_map(self::normalize(...), $includes);
        if ($includes === [] || in_array('.', $normalized, true)) {
            return $includes;
        }

        foreach (self::TEST_ROOTS as $root) {
            if (!in_array($root, $normalized, true) && is_dir($this->rootPath() . DIRECTORY_SEPARATOR . $root)) {
                $includes[] = $root;
            }
        }

        return $includes;
    }

    /** `./`, `.\` and `./tests/` compare as `.` and `tests`: otherwise the scanner lists the same files twice. */
    private static function normalize(mixed $path): string
    {
        $path = (string) preg_replace('#^(\./)+#', '', str_replace('\\', '/', (string) $path));
        $path = rtrim($path, '/');

        return $path === '' ? '.' : $path;
    }

    public function ignoredPaths(): array
    {
        return array_values(array_filter(
            $this->production->ignoredPaths(),
            static fn($path): bool => !in_array(trim(str_replace('\\', '/', (string) $path), '/'), self::TEST_ROOTS, true)
        ));
    }

    public function extensions(): array
    {
        return $this->production->extensions();
    }
}
