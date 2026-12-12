<?php

namespace App\Jobs;

use App\Services\Builder;

class SendInvoice
{
    private Builder $builder;

    public function __construct(Builder $builder)
    {
        $this->builder = $builder;
    }

    public function handle(): void
    {
        $this->builder->build();
    }

    private function build(): void
    {
    }
}
