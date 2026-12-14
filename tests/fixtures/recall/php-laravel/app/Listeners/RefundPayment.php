<?php

namespace App\Listeners;

use App\Events\OrderCancelled;

class RefundPayment
{
    public function handle(OrderCancelled $event): void
    {
    }
}
