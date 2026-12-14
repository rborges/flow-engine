<?php

namespace App\Golden;

// Duas classes com métodos homônimos no mesmo arquivo, classe anônima dentro de método,
// closures, switch, catch múltiplo, ternário, &&, ||, ?? e match (não conta).
final class First
{
    public function run(array $items, ?int $limit): int
    {
        $total = 0;
        foreach ($items as $item) {
            if ($item > 0 && $item < 10) {
                $total += $item;
            } elseif ($item === 0 || $item === -1) {
                $total--;
            } else {
                $total = $limit ?? $total;
            }
        }
        $helper = new class () {
            public function handle(int $x): int
            {
                return $x > 0 ? $x : -$x;
            }
        };

        return $helper->handle($total);
    }

    public function handle(string $kind): string
    {
        switch ($kind) {
            case 'a':
                return 'A';
            case 'b':
            case 'c':
                return 'BC';
            default:
                return match ($kind) {
                    'd' => 'D',
                    default => '?',
                };
        }
    }

    public function attempt(callable $job): mixed
    {
        try {
            return $job();
        } catch (\RuntimeException $e) {
            return null;
        } catch (\LogicException | \TypeError $e) {
            return false;
        } finally {
            $done = true;
        }
    }

    public function loops(int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            while ($i % 3 !== 0) {
                $i++;
            }
            do {
                $out[] = array_map(fn($v) => $v ? 1 : 0, [$i]);
            } while (false);
        }
        $filter = function (int $v): bool {
            if ($v > 2) {
                return true;
            }
            return false;
        };

        return array_filter($out, $filter);
    }
}

final class Second
{
    public function run(): int
    {
        return 1;
    }

    public function only(int $a, int $b): bool
    {
        return ($a && $b) || (!$a && !$b);
    }
}

interface Shaped
{
    public function area(): float;
}
