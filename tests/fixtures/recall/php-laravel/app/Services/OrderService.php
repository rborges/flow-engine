<?php

namespace App\Services;

use App\Events\OrderCancelled;
use App\Events\OrderPaid;
use App\Events\OrderShipped;
use Illuminate\Contracts\Events\Dispatcher;

class OrderService
{
    public function pay(): void
    {
        event(new OrderPaid());
    }

    public function ship(int $orderId): void
    {
        OrderShipped::dispatch($orderId);
    }

    public function cancel(Dispatcher $events): void
    {
        $events->dispatch(new OrderCancelled());
    }
}
