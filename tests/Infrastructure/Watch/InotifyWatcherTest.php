<?php

namespace Tests\Infrastructure\Watch;

use FlowEngine\Infrastructure\Watch\InotifyWatcher;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class InotifyWatcherTest extends TestCase
{
    public function test_forgets_both_indexes_when_a_watch_is_invalidated(): void
    {
        $reflection = new \ReflectionClass(InotifyWatcher::class);
        $watcher = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('watches')->setValue($watcher, [42 => '/project/src']);
        $reflection->getProperty('watchedPaths')->setValue($watcher, ['/project/src' => 42]);

        $reflection->getMethod('forgetWatchDescriptor')->invoke($watcher, 42);

        self::assertSame([], $reflection->getProperty('watches')->getValue($watcher));
        self::assertSame([], $reflection->getProperty('watchedPaths')->getValue($watcher));
    }

    public function test_forgets_a_replaced_directory_by_normalized_path(): void
    {
        $reflection = new \ReflectionClass(InotifyWatcher::class);
        $watcher = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('watches')->setValue($watcher, [7 => '/project/src']);
        $reflection->getProperty('watchedPaths')->setValue($watcher, ['/project/src' => 7]);

        $reflection->getMethod('forgetWatchTree')->invoke($watcher, '/project/src/');

        self::assertSame([], $reflection->getProperty('watches')->getValue($watcher));
        self::assertSame([], $reflection->getProperty('watchedPaths')->getValue($watcher));
    }

    public function test_forgets_every_watch_below_a_removed_directory(): void
    {
        $reflection = new \ReflectionClass(InotifyWatcher::class);
        $watcher = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('watches')->setValue($watcher, [
            7 => '/project/src',
            8 => '/project/src/Nested',
            9 => '/project/tests',
        ]);
        $reflection->getProperty('watchedPaths')->setValue($watcher, [
            '/project/src' => 7,
            '/project/src/Nested' => 8,
            '/project/tests' => 9,
        ]);

        $reflection->getMethod('forgetWatchTree')->invoke($watcher, '/project/src');

        self::assertSame([9 => '/project/tests'], $reflection->getProperty('watches')->getValue($watcher));
        self::assertSame(['/project/tests' => 9], $reflection->getProperty('watchedPaths')->getValue($watcher));
    }

    public function test_reused_descriptor_replaces_the_old_path_alias(): void
    {
        $reflection = new \ReflectionClass(InotifyWatcher::class);
        $watcher = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('watches')->setValue($watcher, [7 => '/project/old']);
        $reflection->getProperty('watchedPaths')->setValue($watcher, ['/project/old' => 7]);

        $reflection->getMethod('rememberWatch')->invoke($watcher, 7, '/project/new');

        self::assertSame([7 => '/project/new'], $reflection->getProperty('watches')->getValue($watcher));
        self::assertSame(['/project/new' => 7], $reflection->getProperty('watchedPaths')->getValue($watcher));
    }

    public function test_a_failing_add_watch_on_an_existing_directory_signals_degradation_instead_of_throwing(): void
    {
        $directory = sys_get_temp_dir() . '/flow-engine-inotify-enospc-' . uniqid('', true);
        mkdir($directory);
        $watcher = $this->watcherWithAdder(static fn(string $path): int|false => false);

        try {
            $this->invoke($watcher, 'addWatch', $directory);

            $signals = $watcher->drainSignals();
            self::assertCount(1, $signals);
            self::assertSame('degraded', $signals[0]['kind']);
            self::assertSame('inotify_add_watch_failed', $signals[0]['reason']);
            self::assertSame(str_replace('\\', '/', $directory), $signals[0]['directory'], 'the watcher keys directories with forward slashes');
            self::assertSame([], $watcher->drainSignals(), 'signals are drained once');
        } finally {
            rmdir($directory);
        }
    }

    public function test_after_degrading_no_further_watches_are_attempted(): void
    {
        $directory = sys_get_temp_dir() . '/flow-engine-inotify-stop-' . uniqid('', true);
        mkdir($directory);
        $attempts = 0;
        $watcher = $this->watcherWithAdder(static function (string $path) use (&$attempts): int|false {
            $attempts++;
            return false;
        });

        try {
            $this->invoke($watcher, 'addWatch', $directory);
            $this->invoke($watcher, 'addWatch', $directory . '/other');

            self::assertSame(1, $attempts);
        } finally {
            rmdir($directory);
        }
    }

    public function test_a_directory_removed_before_the_watch_is_discarded_with_a_warning_and_does_not_degrade(): void
    {
        $missing = sys_get_temp_dir() . '/flow-engine-inotify-missing-' . uniqid('', true);
        $present = sys_get_temp_dir() . '/flow-engine-inotify-present-' . uniqid('', true);
        mkdir($present);
        $watcher = $this->watcherWithAdder(
            static fn(string $path): int|false => $path === str_replace('\\', '/', $present) ? 11 : false
        );

        try {
            $this->invoke($watcher, 'addWatch', $missing);
            $this->invoke($watcher, 'addWatch', $present);

            $signals = $watcher->drainSignals();
            self::assertCount(1, $signals);
            self::assertSame('directory_removed', $signals[0]['kind']);
            self::assertSame(str_replace('\\', '/', $missing), $signals[0]['directory']);

            $watchedPaths = (new \ReflectionClass($watcher))->getProperty('watchedPaths')->getValue($watcher);
            self::assertSame([str_replace('\\', '/', $present) => 11], $watchedPaths, 'the watcher keeps working after dropping the removed directory');
        } finally {
            rmdir($present);
        }
    }

    #[RequiresPhpExtension('inotify')]
    public function test_directory_moves_rebuild_native_watches_without_observing_moved_out_files(): void
    {
        $base = sys_get_temp_dir() . '/flow-engine-inotify-' . uniqid('', true);
        $source = $base . '/src';
        mkdir($source . '/old/nested', 0777, true);
        $watcher = null;

        try {
            $watcher = new InotifyWatcher([$source], static fn(): bool => false, [], $base);
            rename($source . '/old', $source . '/new');

            self::assertTrue($watcher->waitForChange(1));
            $watchedPaths = (new \ReflectionClass($watcher))->getProperty('watchedPaths')->getValue($watcher);
            self::assertArrayHasKey($source . '/new', $watchedPaths);
            self::assertArrayHasKey($source . '/new/nested', $watchedPaths);
            self::assertArrayNotHasKey($source . '/old', $watchedPaths);

            rename($source . '/new', $base . '/moved-out');
            self::assertTrue($watcher->waitForChange(1));
            file_put_contents($base . '/moved-out/nested/after-move.php', '<?php');

            self::assertFalse($watcher->waitForChange(1));
        } finally {
            unset($watcher);
            $this->deleteDirectory($base);
        }
    }

    public function test_a_batch_of_only_ignored_events_skips_the_change_check(): void
    {
        $checks = 0;
        $watcher = $this->watcherForEvents(['storage'], static function () use (&$checks): bool {
            $checks++;
            return true;
        });

        $changed = $this->invoke($watcher, 'handleEvents', [
            ['wd' => 5, 'mask' => 2, 'name' => 'storage'],
        ]);

        self::assertFalse($changed);
        self::assertSame(0, $checks);
    }

    #[RequiresPhpExtension('inotify')]
    public function test_a_batch_with_a_relevant_event_still_runs_the_change_check(): void
    {
        $checks = 0;
        $watcher = $this->watcherForEvents(['storage'], static function () use (&$checks): bool {
            $checks++;
            return false;
        });

        $changed = $this->invoke($watcher, 'handleEvents', [
            ['wd' => 5, 'mask' => IN_MODIFY, 'name' => 'storage'],
            ['wd' => 5, 'mask' => IN_MODIFY, 'name' => 'Service.php'],
        ]);

        self::assertTrue($changed, 'a relevant event reports a change even if the fingerprints did not move yet');
        self::assertSame(1, $checks);
    }

    /** @param string[] $ignoredPaths */
    private function watcherForEvents(array $ignoredPaths, \Closure $hasChanged): InotifyWatcher
    {
        $reflection = new \ReflectionClass(InotifyWatcher::class);
        $watcher = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('watches')->setValue($watcher, [5 => '/project']);
        $reflection->getProperty('watchedPaths')->setValue($watcher, ['/project' => 5]);
        $reflection->getProperty('rootPaths')->setValue($watcher, []);
        $reflection->getProperty('hasChanged')->setValue($watcher, $hasChanged);
        $reflection->getProperty('watchAdder')->setValue($watcher, static fn(string $path): int|false => false);
        (function () use ($ignoredPaths): void {
            $this->ignoredPaths = $ignoredPaths;
            $this->projectRoot = '/project';
        })->call($watcher);

        return $watcher;
    }

    private function watcherWithAdder(\Closure $adder): InotifyWatcher
    {
        // Sem a extensão inotify no host: nada de construtor nem de inotify_add_watch real.
        $reflection = new \ReflectionClass(InotifyWatcher::class);
        $watcher = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('watchAdder')->setValue($watcher, $adder);

        return $watcher;
    }

    private function invoke(InotifyWatcher $watcher, string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionClass($watcher))->getMethod($method)->invoke($watcher, ...$arguments);
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
