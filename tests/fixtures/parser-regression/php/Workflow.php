<?php

namespace ParserRegression\Php;

use RuntimeException;

final class Workflow
{
    public function run(array $items): array
    {
        $this->guard($items);

        return array_map([$this, 'normalize'], $items);
    }

    private function guard(array $items): void
    {
        if ($items === []) {
            throw new RuntimeException('empty');
        }
    }

    private function normalize(string $item): string
    {
        return trim($item);
    }
}

