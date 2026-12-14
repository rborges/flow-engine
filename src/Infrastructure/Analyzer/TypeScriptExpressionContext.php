<?php

namespace FlowEngine\Infrastructure\Analyzer;

/**
 * Bounded look at the code before a position, shared by the TypeScript lexical scanner and JSX tracking.
 */
final class TypeScriptExpressionContext
{
    /** Bytes of preceding code that the per-character heuristics may inspect. */
    public const LOOKBEHIND_BYTES = 4096;

    /**
     * The code before $end on the current line, preceded by the history of earlier
     * lines. Bounded to LOOKBEHIND_BYTES like that history, so a single huge line
     * (a minified bundle) cannot make every per-character check rescan the line.
     */
    public static function lookbehind(string $history, string $line, int $end): string
    {
        $start = max(0, $end - self::LOOKBEHIND_BYTES);
        $tail = substr($line, $start, $end - $start);

        return $start > 0 ? $tail : $history . ' ' . $tail;
    }

    /** History of earlier code lines with $code appended, bounded to LOOKBEHIND_BYTES. */
    public static function appendHistory(string $history, string $code): string
    {
        return substr(trim($history . ' ' . $code), -self::LOOKBEHIND_BYTES);
    }

    /** A construct (`function`, `class`, a JSX tag) after $prefix is an expression, not a declaration. */
    public static function startsExpression(string $prefix): bool
    {
        if ($prefix === '' || preg_match('/\b(?:export|export\s+default|declare)\s*$/', $prefix) === 1) {
            return false;
        }

        return preg_match('/(?:[=(:,\[!&|?;+*%~^<>\/-]|=>)\s*$/', $prefix) === 1
            || preg_match('/\b(?:return|throw|case|yield|await|new|void|typeof|delete)\s*$/', $prefix) === 1;
    }
}
