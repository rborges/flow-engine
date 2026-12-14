<?php

namespace Tests\Infrastructure\Analyzer\Visitors;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use PHPUnit\Framework\TestCase;

/**
 * T51: what one file says about event registration and dispatch (edges come later, across files).
 */
final class EventFlowVisitorTest extends TestCase
{
    /** @return array<string, array<int, array<string, mixed>>> */
    private function events(string $code): array
    {
        $file = tempnam(sys_get_temp_dir(), 'flow_ev_') . '.php';
        file_put_contents($file, $code);

        try {
            return (new AstParser(new DefaultNodeFactory()))->parse($file)['events'] ?? [];
        } finally {
            @unlink($file);
        }
    }

    public function test_event_listen_with_class_registers_listener_without_method(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App\Providers;

use App\Events\Paid;
use App\Listeners\Receipt;
use Illuminate\Support\Facades\Event;

class Boot
{
    public function boot(): void
    {
        Event::listen(Paid::class, Receipt::class);
    }
}
PHP);

        self::assertCount(1, $events['registrations']);
        self::assertSame('App\Events\Paid', $events['registrations'][0]['event']);
        self::assertSame('App\Listeners\Receipt', $events['registrations'][0]['listener']);
        self::assertNull($events['registrations'][0]['method']);
        self::assertSame('listen', $events['registrations'][0]['kind']);
    }

    public function test_event_listen_with_array_callable_and_legacy_string_names_the_method(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App\Providers;

use App\Events\Paid;
use App\Listeners\Receipt;
use Illuminate\Support\Facades\Event;

class Boot
{
    public function boot(): void
    {
        Event::listen(Paid::class, [Receipt::class, 'onPaid']);
        Event::listen(Paid::class, 'App\Listeners\Audit@record');
        Event::listen(Paid::class, function ($event) {});
    }
}
PHP);

        self::assertCount(2, $events['registrations']);
        self::assertSame(['App\Listeners\Receipt', 'onPaid'], [$events['registrations'][0]['listener'], $events['registrations'][0]['method']]);
        self::assertSame(['App\Listeners\Audit', 'record'], [$events['registrations'][1]['listener'], $events['registrations'][1]['method']]);
    }

    public function test_event_listen_is_ignored_when_event_is_not_the_facade(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App;

use App\Events\Paid;
use App\Listeners\Receipt;

class Event
{
    public static function listen($e, $l) {}
}

class Boot
{
    public function boot(): void
    {
        Event::listen(Paid::class, Receipt::class);
    }
}
PHP);

        self::assertArrayNotHasKey('registrations', $events);
    }

    public function test_listen_property_of_an_event_service_provider_registers_every_listener_in_order(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App\Providers;

use App\Events\Paid;
use App\Events\Shipped;
use App\Listeners\A;
use App\Listeners\B;
use App\Listeners\C;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        Paid::class => [A::class, B::class],
        Shipped::class => [[C::class, 'shipped']],
    ];
}
PHP);

        $pairs = array_map(
            static fn(array $r): string => $r['event'] . '=>' . $r['listener'] . '::' . ($r['method'] ?? '-'),
            $events['registrations']
        );
        self::assertSame([
            'App\Events\Paid=>App\Listeners\A::-',
            'App\Events\Paid=>App\Listeners\B::-',
            'App\Events\Shipped=>App\Listeners\C::shipped',
        ], $pairs);
        self::assertSame([0, 1, 2], array_column($events['registrations'], 'seq'));
        self::assertSame('property', $events['registrations'][0]['kind']);
    }

    public function test_listen_property_outside_an_event_service_provider_is_ignored(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App;

use App\Events\Paid;
use App\Listeners\A;

class Unrelated
{
    protected $listen = [Paid::class => [A::class]];
}
PHP);

        self::assertArrayNotHasKey('registrations', $events);
    }

    public function test_handler_is_discovered_by_parameter_type_only_under_a_listeners_namespace(): void
    {
        $listener = <<<'PHP'
<?php
namespace App\Listeners;

use App\Events\Paid;

class Receipt
{
    public function handle(Paid $event): void {}
    public function handleLate(Paid|null $event): void {}
    public function helper(Paid $event): void {}
    private function handleHidden(Paid $event): void {}
}
PHP;
        $events = $this->events($listener);
        $found = array_map(static fn(array $h): string => $h['listener'] . '::' . $h['method'] . '@' . $h['event'], $events['handlers']);
        self::assertSame([
            'App\Listeners\Receipt::handle@App\Events\Paid',
            'App\Listeners\Receipt::handleLate@App\Events\Paid',
        ], $found);

        $elsewhere = $this->events(str_replace('App\Listeners', 'App\Jobs', $listener));
        self::assertArrayNotHasKey('handlers', $elsewhere);
    }

    public function test_invokable_listener_and_union_types_register_one_handler_per_event(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App\Listeners;

use App\Events\Paid;
use App\Events\Refunded;

class Ledger
{
    public function __invoke(Paid|Refunded $event): void {}
}
PHP);

        self::assertSame(
            ['App\Events\Paid', 'App\Events\Refunded'],
            array_column($events['handlers'], 'event')
        );
        self::assertSame('__invoke', $events['handlers'][0]['method']);
    }

    public function test_dispatch_sites_record_the_dispatching_node_and_event(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App\Services;

use App\Events\Paid;
use App\Events\Shipped;
use App\Events\Cancelled;
use App\Events\Refunded;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Event;

class Orders
{
    public function __construct(private Dispatcher $events) {}

    public function pay(): void
    {
        event(new Paid());
    }

    public function ship(): void
    {
        Shipped::dispatch(1);
    }

    public function facade(): void
    {
        Event::dispatch(new Cancelled());
    }

    public function injected(Dispatcher $dispatcher): void
    {
        $dispatcher->dispatch(new Refunded());
    }

    public function viaProperty(): void
    {
        $this->events->dispatch(new Paid());
    }

    public function viaVariable(): void
    {
        $event = new Cancelled();
        event($event);
    }

    public function viaParameter(Refunded $refunded): void
    {
        event($refunded);
    }
}
PHP);

        $sites = array_map(static fn(array $d): string => $d['from'] . ' => ' . $d['event'], $events['dispatches']);
        self::assertSame([
            'App\Services\Orders::pay => App\Events\Paid',
            'App\Services\Orders::ship => App\Events\Shipped',
            'App\Services\Orders::facade => App\Events\Cancelled',
            'App\Services\Orders::injected => App\Events\Refunded',
            'App\Services\Orders::viaProperty => App\Events\Paid',
            'App\Services\Orders::viaVariable => App\Events\Cancelled',
            'App\Services\Orders::viaParameter => App\Events\Refunded',
        ], $sites);
    }

    public function test_dispatch_on_an_untyped_or_foreign_receiver_is_not_recorded(): void
    {
        $events = $this->events(<<<'PHP'
<?php
namespace App\Services;

use App\Events\Paid;
use App\Support\Bus;

class Orders
{
    public function untyped($dispatcher): void
    {
        $dispatcher->dispatch(new Paid());
    }

    public function foreign(Bus $bus): void
    {
        $bus->dispatch(new Paid());
    }
}
PHP);

        self::assertArrayNotHasKey('dispatches', $events);
    }

    public function test_a_file_without_events_has_no_events_key(): void
    {
        self::assertSame([], $this->events('<?php class Plain { public function run(): void {} }'));
    }
}
