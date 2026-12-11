<?php

namespace App\Jobs;

use App\Services\Builder;

class ProcessReport
{
    public function handle(Builder $b): void
    {
        $b->build();
    }

    private function build(): void
    {
    }
}
