<?php

namespace FlowEngine\Application\AppMap;

/**
 * Leitura de chamadas em código Python/JS já sem comentários: parênteses balanceados, argumentos e strings literais.
 */
final class SourceCalls
{
    private const PAIRS = ['(' => ')', '[' => ']', '{' => '}'];

    /**
     * Posição do fechamento do delimitador aberto em $open, pulando strings; null se não fecha.
     */
    public static function closing(string $src, int $open): ?int
    {
        $stack = [];
        $length = strlen($src);
        for ($i = $open; $i < $length; $i++) {
            $char = $src[$i];
            if ($char === '"' || $char === "'" || $char === '`') {
                $i = self::stringEnd($src, $i);
                if ($i === null) {
                    return null;
                }
                continue;
            }
            if (isset(self::PAIRS[$char])) {
                $stack[] = self::PAIRS[$char];
            } elseif (in_array($char, self::PAIRS, true)) {
                if (array_pop($stack) !== $char) {
                    return null;
                }
                if ($stack === []) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Argumentos separados pelas vírgulas de nível zero.
     *
     * @return string[]
     */
    public static function split(string $inner): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $char = $inner[$i];
            if ($char === '"' || $char === "'" || $char === '`') {
                $i = self::stringEnd($inner, $i) ?? $length;
            } elseif (isset(self::PAIRS[$char])) {
                $depth++;
            } elseif (in_array($char, self::PAIRS, true)) {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = trim(substr($inner, $start, $i - $start));
                $start = $i + 1;
            }
        }
        $parts[] = trim(substr($inner, $start));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    /**
     * Valor de uma string literal simples; null para expressão, f-string ou template com interpolação.
     */
    public static function string(string $expr): ?string
    {
        if (preg_match('/^([rRuU]{0,2})("|\'|`)(.*)\2$/s', trim($expr), $m) !== 1 || str_contains($m[3], $m[2])) {
            return null;
        }
        if ($m[2] === '`' && str_contains($m[3], '${')) {
            return null;
        }

        return stripos($m[1], 'r') !== false ? $m[3] : (string) preg_replace('/\\\\(.)/', '$1', $m[3]);
    }

    /**
     * Argumentos da chamada cujo `(` está em $open, e a posição logo depois do `)`.
     *
     * @return array{0: string[], 1: int}|null
     */
    public static function arguments(string $src, int $open): ?array
    {
        $close = self::closing($src, $open);

        return $close === null ? null : [self::split(substr($src, $open + 1, $close - $open - 1)), $close + 1];
    }

    /**
     * Mesmo código com o conteúdo das strings trocado por espaços, para buscar chamadas sem casar texto de string.
     */
    public static function maskStrings(string $src): string
    {
        $out = '';
        $copied = 0;
        $length = strlen($src);
        for ($i = 0; $i < $length; $i++) {
            if ($src[$i] !== '"' && $src[$i] !== "'" && $src[$i] !== '`') {
                continue;
            }
            $end = self::stringEnd($src, $i);
            if ($end === null) {
                continue;
            }
            $out .= substr($src, $copied, $i + 1 - $copied) . CommentScanner::blank(substr($src, $i + 1, $end - $i - 1));
            $copied = $end;
            $i = $end;
        }

        return $out . substr($src, $copied);
    }

    private static function stringEnd(string $src, int $start): ?int
    {
        $quote = $src[$start];
        $triple = $quote !== '`' && substr($src, $start, 3) === str_repeat($quote, 3);
        $delimiter = $triple ? str_repeat($quote, 3) : $quote;
        $length = strlen($src);
        for ($i = $start + strlen($delimiter); $i < $length; $i++) {
            if ($src[$i] === '\\') {
                $i++;
                continue;
            }
            if (substr($src, $i, strlen($delimiter)) === $delimiter) {
                return $i + strlen($delimiter) - 1;
            }
            if (!$triple && $quote !== '`' && $src[$i] === "\n") {
                return null;
            }
        }

        return null;
    }
}
