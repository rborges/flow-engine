<?php

namespace App\Listeners;

use App\Events\OrderPaid;

class SendReceipt
{
    public function handle(OrderPaid $event): void
    {
    }
}
