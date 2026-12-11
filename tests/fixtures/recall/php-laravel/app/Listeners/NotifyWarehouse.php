<?php

namespace App\Listeners;

// Untyped parameter: only the `$listen` entry of EventServiceProvider reaches this listener.
class NotifyWarehouse
{
    /** @param \App\Events\OrderPaid $event */
    public function handle($event): void
    {
    }
}
