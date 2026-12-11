<?php

namespace Tests\Infrastructure\Watch;

use FlowEngine\Infrastructure\Repository\SourcesChangedDuringAnalysisException;
use FlowEngine\Infrastructure\Watch\PollingWatcher;
use FlowEngine\Infrastructure\Watch\WatchLoop;
use FlowEngine\Infrastructure\Watch\Watcher;
use PHPUnit\Framework\TestCase;

final class WatchLoopTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->events = [];
    }

    public function test_retries_immediately_when_sources_change_during_analysis_and_then_publishes(): void
    {
        $calls = 0;
        $loop = $this->loop(
            $this->scriptedWatcher([true]),
            function () use (&$calls): array {
                $calls++;
                if ($calls < 3) {
                    throw SourcesChangedDuringAnalysisException::duringAnalysis();
                }

                return ['event' => 'change', 'hash' => 'h'];
            },
        );

        $loop->tick();

        self::assertSame(3, $calls);
        self::assertSame(
            [
                ['event' => 'retry', 'reason' => 'sources_changed', 'attempt' => 2],
                ['event' => 'retry', 'reason' => 'sources_changed', 'attempt' => 3],
                ['event' => 'change', 'hash' => 'h'],
            ],
            $this->events,
        );
    }

    public function test_gives_up_after_the_attempt_limit_emits_error_and_keeps_watching(): void
    {
        $calls = 0;
        $watcher = $this->scriptedWatcher([true, true]);
        $loop = $this->loop($watcher, function () use (&$calls): array {
            $calls++;
            if ($calls <= WatchLoop::MAX_SOURCE_CHANGE_ATTEMPTS) {
                throw SourcesChangedDuringAnalysisException::duringAnalysis();
            }

            return ['event' => 'change', 'hash' => 'recovered'];
        });

        $loop->tick();

        $error = end($this->events);
        self::assertSame('error', $error['event']);
        self::assertSame('sources_changed', $error['reason']);
        self::assertSame(WatchLoop::MAX_SOURCE_CHANGE_ATTEMPTS, $error['attempts']);
        self::assertSame(WatchLoop::MAX_SOURCE_CHANGE_ATTEMPTS, $calls);

        // O laço não morreu: a próxima mudança dispara nova análise e ela publica.
        $loop->tick();

        self::assertSame(['event' => 'change', 'hash' => 'recovered'], end($this->events));
    }

    public function test_any_other_throwable_becomes_an_error_event_and_the_loop_survives(): void
    {
        $calls = 0;
        $loop = $this->loop($this->scriptedWatcher([true, true]), function () use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                throw new \LogicException('parser exploded');
            }

            return ['event' => 'change'];
        });

        $loop->tick();
        $loop->tick();

        self::assertSame(
            [
                ['event' => 'error', 'message' => 'parser exploded', 'class' => \LogicException::class],
                ['event' => 'change'],
            ],
            $this->events,
        );
    }

    public function test_a_failing_watcher_wait_becomes_an_error_event_and_pauses_instead_of_spinning(): void
    {
        $slept = [];
        $watcher = $this->scriptedWatcher([new \RuntimeException('hasChanged failed')]);
        $loop = new WatchLoop(
            $watcher,
            fn(): Watcher => new PollingWatcher(static fn(): bool => false),
            static fn(): array => ['event' => 'change'],
            fn(array $event) => $this->events[] = $event,
            2,
            'auto',
            sleep: function (int $seconds) use (&$slept): void {
                $slept[] = $seconds;
            },
        );

        $loop->tick();

        self::assertSame([['event' => 'error', 'message' => 'hasChanged failed', 'class' => \RuntimeException::class]], $this->events);
        self::assertSame([2], $slept);
    }

    public function test_a_degraded_native_watcher_is_replaced_by_polling_with_a_visible_event_and_a_reanalysis(): void
    {
        $watcher = $this->scriptedWatcher([false], [[
            ['kind' => 'degraded', 'reason' => 'inotify_add_watch_failed', 'directory' => '/p/src', 'detail' => 'No space left on device'],
        ]]);
        $loop = $this->loop($watcher, static fn(): array => ['event' => 'change']);

        $loop->tick();

        self::assertSame('polling', $loop->watcher()->type());
        self::assertSame(
            [
                [
                    'event' => 'watcher',
                    'mode' => 'auto',
                    'selected' => 'polling',
                    'reason' => 'inotify_add_watch_failed',
                    'directory' => '/p/src',
                    'detail' => 'No space left on device',
                ],
                ['event' => 'change'],
            ],
            $this->events,
        );
    }

    public function test_a_directory_removed_signal_only_warns_and_keeps_the_native_watcher(): void
    {
        $watcher = $this->scriptedWatcher([false], [[
            ['kind' => 'directory_removed', 'reason' => 'directory_removed_before_watch', 'directory' => '/p/gone'],
        ]]);
        $loop = $this->loop($watcher, static fn(): array => ['event' => 'change']);

        $loop->tick();

        self::assertSame(
            [['event' => 'warning', 'reason' => 'directory_removed_before_watch', 'directory' => '/p/gone']],
            $this->events,
        );
        self::assertSame('native', $loop->watcher()->type());
    }

    public function test_start_announces_the_selected_watcher_and_a_boot_time_degradation(): void
    {
        $healthy = $this->loop($this->scriptedWatcher([]), static fn(): array => ['event' => 'change']);
        $healthy->start();
        self::assertSame([['event' => 'watcher', 'mode' => 'auto', 'selected' => 'native']], $this->events);

        $this->events = [];
        $degraded = $this->loop($this->scriptedWatcher([], [[
            ['kind' => 'degraded', 'reason' => 'inotify_add_watch_failed', 'directory' => '/p'],
        ]]), static fn(): array => ['event' => 'change']);
        $degraded->start();

        self::assertCount(1, $this->events);
        self::assertSame('polling', $this->events[0]['selected']);
        self::assertSame('inotify_add_watch_failed', $this->events[0]['reason']);
    }

    /**
     * @param \Closure(): array<string, mixed> $analyze
     */
    private function loop(Watcher $watcher, \Closure $analyze): WatchLoop
    {
        return new WatchLoop(
            $watcher,
            fn(): Watcher => new PollingWatcher(static fn(): bool => false),
            $analyze,
            fn(array $event) => $this->events[] = $event,
            1,
            'auto',
            sleep: static function (int $seconds): void {
            },
        );
    }

    /**
     * @param array<int, bool|\Throwable> $waits
     * @param array<int, array<int, array<string, mixed>>> $signalBatches
     */
    private function scriptedWatcher(array $waits, array $signalBatches = []): Watcher
    {
        return new class($waits, $signalBatches) implements Watcher {
            public function __construct(private array $waits, private array $signalBatches)
            {
            }

            public function waitForChange(int $intervalSeconds): bool
            {
                $next = array_shift($this->waits) ?? false;
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }

            public function type(): string
            {
                return 'native';
            }

            public function drainSignals(): array
            {
                return array_shift($this->signalBatches) ?? [];
            }
        };
    }
}
