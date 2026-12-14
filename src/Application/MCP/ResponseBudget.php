<?php

namespace FlowEngine\Application\MCP;

/**
 * Fits a tool result into `max_chars` characters (UTF-8 code points): unchanged when it fits, otherwise a JSON
 * envelope with a digest (no offset) or a raw window of the original starting at `offset`.
 */
final class ResponseBudget
{
    public const MIN_MAX_CHARS = 512;

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /** Digest levels from most to least detailed: list items, nested object keys, string chars, container depth. */
    private const JSON_LEVELS = [
        ['items' => 20, 'keys' => 40, 'string' => 300, 'depth' => 8],
        ['items' => 10, 'keys' => 20, 'string' => 160, 'depth' => 6],
        ['items' => 5, 'keys' => 10, 'string' => 100, 'depth' => 5],
        ['items' => 3, 'keys' => 6, 'string' => 60, 'depth' => 4],
        ['items' => 1, 'keys' => 3, 'string' => 40, 'depth' => 3],
        ['items' => 0, 'keys' => 2, 'string' => 30, 'depth' => 2],
        ['items' => 0, 'keys' => 0, 'string' => 20, 'depth' => 1],
    ];

    public function assertMaxChars(int $maxChars): void
    {
        if ($maxChars < self::MIN_MAX_CHARS) {
            throw new \InvalidArgumentException('max_chars must be at least ' . self::MIN_MAX_CHARS . '.');
        }
    }

    /** @param ?string $expectHash `originalHash` of the output the window must come from (from `continuation.arguments`) */
    public function apply(string $text, int $maxChars, ?int $offset, ?string $expectHash = null): string
    {
        $this->assertMaxChars($maxChars);

        if ($offset === null && mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }

        $text = mb_scrub($text, 'UTF-8');
        $base = [
            'truncated' => true,
            'maxChars' => $maxChars,
            'originalChars' => mb_strlen($text, 'UTF-8'),
            'originalHash' => substr(hash('sha256', $text), 0, 16),
        ];

        if ($offset !== null && $expectHash !== null && !hash_equals($base['originalHash'], $expectHash)) {
            throw new \InvalidArgumentException(
                "The output changed since the first window (originalHash is now {$base['originalHash']}, expect_hash was "
                . mb_substr($expectHash, 0, 32, 'UTF-8') . "): restart from offset 0 with expect_hash {$base['originalHash']}."
            );
        }

        return $offset === null
            ? $this->digest($text, $base, $maxChars)
            : $this->window($text, $base, $maxChars, $offset);
    }

    /** @param array<string, mixed> $base */
    private function window(string $text, array $base, int $maxChars, int $offset): string
    {
        $total = $base['originalChars'];
        if ($offset < 0 || $offset > $total) {
            throw new \InvalidArgumentException("offset {$offset} is beyond the payload (originalChars: {$total}).");
        }

        $build = function (int $length) use ($text, $base, $maxChars, $offset, $total): array {
            $end = $offset + $length;

            return array_replace($base, [
                'truncated' => $offset > 0 || $end < $total,
                'offset' => $offset,
                'chunk' => mb_substr($text, $offset, $length, 'UTF-8'),
                'continuation' => $end < $total ? ['arguments' => $this->continuation($maxChars, $end, $base)] : null,
            ]);
        };

        return $this->largestFitting(0, $total - $offset, $build, $maxChars)
            ?? throw new \LogicException('The window envelope does not fit max_chars.');
    }

    /**
     * @param array<string, mixed> $base
     * @return array{max_chars: int, offset: int, expect_hash: string}
     */
    private function continuation(int $maxChars, int $offset, array $base): array
    {
        return ['max_chars' => $maxChars, 'offset' => $offset, 'expect_hash' => $base['originalHash']];
    }

    /** @param array<string, mixed> $base */
    private function digest(string $text, array $base, int $maxChars): string
    {
        $decoded = $this->decodeJson($text);
        $format = $decoded !== null ? 'json' : (preg_match('/^(#{1,6} |```)/m', $text) === 1 ? 'markdown' : 'text');
        $base += [
            'format' => $format,
            'continuation' => ['arguments' => $this->continuation($maxChars, 0, $base)],
        ];

        $fitted = $decoded !== null
            ? $this->jsonDigest($decoded[0], $base, $maxChars)
            : $this->textDigest($text, $base, $maxChars);

        return $fitted ?? $this->encodeWithin($base + ['digest' => null], $maxChars)
            ?? throw new \LogicException('The digest envelope does not fit max_chars.');
    }

    /** @return array{0: array<mixed>|object}|null the decoded value when the text is a JSON object or array */
    private function decodeJson(string $text): ?array
    {
        $trimmed = ltrim($text);
        if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
            return null;
        }
        $value = json_decode($text, false, 2048);

        return is_array($value) || is_object($value) ? [$value] : null;
    }

    /** @param array<string, mixed> $base */
    private function jsonDigest(mixed $value, array $base, int $maxChars): ?string
    {
        foreach (self::JSON_LEVELS as $limits) {
            $omitted = ['items' => 0, 'keys' => 0, 'stringsShortened' => 0, 'containersCollapsed' => 0];
            [$digest, $topOmitted] = $this->reduce($value, $limits, 0, $omitted);
            if ($topOmitted > 0) {
                $digest[] = ['omittedItems' => $topOmitted];
            }
            $encoded = $this->encodeWithin($base + ['digest' => $digest, 'omitted' => $omitted], $maxChars);
            if ($encoded !== null) {
                return $encoded;
            }
        }

        return null;
    }

    /**
     * @param array{items: int, keys: int, string: int, depth: int} $limits
     * @param array<string, int> $omitted
     * @return array{0: mixed, 1: int} the reduced value and, for a list, how many items were left out
     */
    private function reduce(mixed $value, array $limits, int $depth, array &$omitted): array
    {
        if (is_string($value)) {
            return [$this->shorten($value, $limits['string'], $omitted), 0];
        }
        if (!is_array($value) && !is_object($value)) {
            return [$value, 0];
        }

        $isList = is_array($value);
        $entries = $isList ? $value : get_object_vars($value);
        $count = count($entries);
        if ($depth >= $limits['depth'] && $count > 0) {
            $omitted['containersCollapsed']++;

            return [$isList ? "[list of {$count} items collapsed]" : "{object with {$count} keys collapsed}", 0];
        }

        $keep = $isList ? $limits['items'] : ($depth === 0 ? $count : $limits['keys']);
        $out = [];
        foreach (array_slice($entries, 0, $keep, true) as $key => $child) {
            [$reduced, $childOmitted] = $this->reduce($child, $limits, $depth + 1, $omitted);
            if ($isList) {
                $out[] = $reduced;
                if ($childOmitted > 0) {
                    $out[] = ['omittedItems' => $childOmitted];
                }
                continue;
            }
            $out[(string) $key] = $reduced;
            if ($childOmitted > 0) {
                $marker = $key . 'Omitted';
                while (array_key_exists($marker, $entries) || array_key_exists($marker, $out)) {
                    $marker = '…' . $marker;
                }
                $out[$marker] = $childOmitted;
            }
        }

        $left = $count - min($keep, $count);
        if ($isList) {
            $omitted['items'] += $left;

            return [$out, $left];
        }
        if ($left > 0) {
            $omitted['keys'] += $left;
            $out[array_key_exists('omittedKeys', $entries) ? '…omittedKeys' : 'omittedKeys'] = $left;
        }

        return [(object) $out, 0];
    }

    /** @param array<string, int> $omitted */
    private function shorten(string $value, int $limit, array &$omitted): string
    {
        $length = mb_strlen($value, 'UTF-8');
        if ($length <= $limit) {
            return $value;
        }
        $omitted['stringsShortened']++;

        return mb_substr($value, 0, $limit, 'UTF-8') . '… [+' . ($length - $limit) . ' chars]';
    }

    /** @param array<string, mixed> $base */
    private function textDigest(string $text, array $base, int $maxChars): ?string
    {
        $lines = preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $total = $base['originalChars'];
        $build = static function (string $head, int $shown, bool $lineCut) use ($base, $lines, $total): array {
            return $base + ['digest' => [
                'head' => $head,
                'lineCut' => $lineCut,
                'linesShown' => $shown,
                'linesOmitted' => count($lines) - $shown,
                'charsOmitted' => $total - mb_strlen($head, 'UTF-8'),
            ]];
        };

        $byLines = $this->largestFitting(
            1,
            count($lines),
            static fn(int $shown): array => $build(implode('', array_slice($lines, 0, $shown)), $shown, false),
            $maxChars
        );
        if ($byLines !== null) {
            return $byLines;
        }

        $first = $lines[0] ?? '';

        return $this->largestFitting(
            1,
            mb_strlen($first, 'UTF-8'),
            static fn(int $chars): array => $build(mb_substr($first, 0, $chars, 'UTF-8'), 0, true),
            $maxChars
        );
    }

    /**
     * Largest n in [low, high] whose envelope fits, by binary search (the envelope grows with n).
     *
     * @param \Closure(int): array<string, mixed> $build
     */
    private function largestFitting(int $low, int $high, \Closure $build, int $maxChars): ?string
    {
        if ($high < $low) {
            return null;
        }
        $whole = $this->encodeWithin($build($high), $maxChars);
        if ($whole !== null) {
            return $whole;
        }

        $best = null;
        $high--;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $encoded = $this->encodeWithin($build($middle), $maxChars);
            if ($encoded === null) {
                $high = $middle - 1;
                continue;
            }
            $best = $encoded;
            $low = $middle + 1;
        }

        return $best;
    }

    /** @param array<string, mixed> $envelope */
    private function encodeWithin(array $envelope, int $maxChars): ?string
    {
        $encoded = json_encode($envelope, self::FLAGS);

        return mb_strlen($encoded, 'UTF-8') <= $maxChars ? $encoded : null;
    }
}
