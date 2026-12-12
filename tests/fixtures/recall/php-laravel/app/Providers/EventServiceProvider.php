<?php

namespace App\Providers;

use App\Events\OrderPaid;
use App\Listeners\SendReceipt;
use Illuminate\Support\Facades\Event;

class EventServiceProvider
{
    public function boot(): void
    {
        Event::listen(OrderPaid::class, SendReceipt::class);
    }
}
