<?php

namespace App\Providers;

use App\Events\OrderCancelled;
use App\Events\OrderPaid;
use App\Events\OrderShipped;
use App\Listeners\NotifyWarehouse;
use App\Listeners\RefundPayment;
use App\Listeners\SendReceipt;
use App\Listeners\TrackShipment;
use Illuminate\Support\Facades\Event;

class EventServiceProvider
{
    protected $listen = [
        OrderPaid::class => [
            NotifyWarehouse::class,
        ],
        OrderCancelled::class => [
            RefundPayment::class,
        ],
    ];

    public function boot(): void
    {
        Event::listen(OrderPaid::class, SendReceipt::class);
        Event::listen(OrderShipped::class, [TrackShipment::class, 'onShipped']);
    }
}
