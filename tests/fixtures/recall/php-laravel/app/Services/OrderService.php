<?php

namespace App\Services;

use App\Events\OrderPaid;

class OrderService
{
    public function pay(): void
    {
        event(new OrderPaid());
    }
}
