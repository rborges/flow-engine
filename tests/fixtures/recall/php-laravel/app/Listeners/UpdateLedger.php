<?php

namespace App\Listeners;

use App\Events\OrderPaid;

// Not registered anywhere: found by the type of the handle() parameter (Laravel auto-discovery).
class UpdateLedger
{
    public function handle(OrderPaid $event): void
    {
    }
}
