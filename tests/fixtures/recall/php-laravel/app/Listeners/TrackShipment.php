<?php

namespace App\Listeners;

use App\Events\OrderShipped;

class TrackShipment
{
    public function onShipped(OrderShipped $event): void
    {
    }
}
