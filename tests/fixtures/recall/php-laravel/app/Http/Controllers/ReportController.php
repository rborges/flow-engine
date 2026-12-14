<?php

namespace App\Http\Controllers;

use App\Services\Builder;

class ReportController
{
    public function show(Builder $builder, int $id): void
    {
        $builder->build();
    }

    private function build(): void
    {
    }
}
