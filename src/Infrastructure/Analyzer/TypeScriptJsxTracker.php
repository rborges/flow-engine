<?php

namespace FlowEngine\Infrastructure\Analyzer;

/**
 * JSX context stack of a .jsx/.tsx file, one character at a time: `code`, a `tag` (its markup,
 * attribute quotes and `{...}` expressions) and the `children` text of an element (and its
 * `{...}` expressions). Shared by the lexical scanner and by TypeScriptJsxEdgeMask.
 *
 * @phpstan-type JsxContext array{type: string, closing?: bool, braceDepth?: int, lastNonSpace?: string, expressionDepth?: int, attributeQuote?: string|null, typeArgumentDepth?: int}
 */
final class TypeScriptJsxTracker
{
    /** @return array{type: string, closing: bool, braceDepth: int, lastNonSpace: string, attributeQuote: string|null, typeArgumentDepth: int} */
    public function newTagContext(string $nextChar): array
    {
        return [
            'type' => 'tag',
            'closing' => $nextChar === '/',
            'braceDepth' => 0,
            'lastNonSpace' => '<',
            'attributeQuote' => null,
            'typeArgumentDepth' => 0,
        ];
    }

    /**
     * Inside a quoted attribute value: true (the character is attribute text), closing the quote on its match.
     *
     * @param array<int, JsxContext> $contexts
     */
    public function continueAttributeValue(array &$contexts, string $char): bool
    {
        $index = array_key_last($contexts);
        $context = $contexts[$index];
        if ($context['type'] !== 'tag' || ($context['braceDepth'] ?? 0) !== 0 || ($context['attributeQuote'] ?? null) === null) {
            return false;
        }

        if ($char === $context['attributeQuote']) {
            $contexts[$index]['attributeQuote'] = null;
        }

        return true;
    }

    /** @param array<int, JsxContext> $contexts */
    public function isText(array $contexts): bool
    {
        $context = $contexts[array_key_last($contexts)];
        $expressionDepth = $context['type'] === 'children'
            ? ($context['expressionDepth'] ?? 0)
            : ($context['braceDepth'] ?? 0);

        return $context['type'] === 'children' && $expressionDepth === 0;
    }

    /**
     * A character of element text: true when it is plain text; `<` opens a tag and `{` an expression (false).
     *
     * @param array<int, JsxContext> $contexts
     */
    public function scanText(array &$contexts, string $char, string $next): bool
    {
        if ($char === '<') {
            $contexts[] = $this->newTagContext($next);

            return false;
        }

        return $char !== '{';
    }

    /** @param array<int, JsxContext> $contexts */
    public function isTagMarkup(array $contexts): bool
    {
        $context = $contexts[array_key_last($contexts)];

        return $context['type'] === 'tag' && ($context['braceDepth'] ?? 0) === 0;
    }

    /**
     * A character of tag markup: what the structural code gets for it (a blank for an opening
     * attribute quote, the character otherwise), or null for `{` and `>`, which the scanner reads as code.
     *
     * @param array<int, JsxContext> $contexts
     */
    public function scanTagMarkup(array &$contexts, string $char): ?string
    {
        $index = array_key_last($contexts);
        if ($char === "'" || $char === '"') {
            $contexts[$index]['attributeQuote'] = $char;

            return ' ';
        }
        if ($char === '{' || $char === '>') {
            return null;
        }

        if ($char === '<' && ($contexts[$index]['lastNonSpace'] ?? '') !== '<') {
            $contexts[$index]['typeArgumentDepth']++;
        }
        if (!ctype_space($char)) {
            $contexts[$index]['lastNonSpace'] = $char;
        }

        return $char;
    }

    /** @param array<int, JsxContext> $contexts */
    public function insideExpression(array $contexts): bool
    {
        return ($contexts[array_key_last($contexts)]['type'] ?? '') !== 'code';
    }

    /**
     * Context change after a code character the scanner kept (not one that opened a tag).
     *
     * @param array<int, JsxContext> $contexts
     */
    public function advance(array &$contexts, string $char, bool $wasText, bool $wasTagMarkup): void
    {
        $index = array_key_last($contexts);
        if ($wasText && $char === '{') {
            $contexts[$index]['expressionDepth'] = 1;

            return;
        }

        if ($wasTagMarkup) {
            $this->advanceTagMarkup($contexts, $char);

            return;
        }

        $depthKey = ['children' => 'expressionDepth', 'tag' => 'braceDepth'][$contexts[$index]['type']] ?? null;
        if ($depthKey !== null && ($contexts[$index][$depthKey] ?? 0) > 0) {
            $this->countExpressionBrace($contexts, $index, $depthKey, $char);
        }
    }

    /**
     * `{`/`}` inside a JSX expression: one level deeper or shallower.
     *
     * @param array<int, JsxContext> $contexts
     */
    public function countExpressionBrace(array &$contexts, int $index, string $depthKey, string $char): void
    {
        if ($char === '{') {
            $contexts[$index][$depthKey] = ($contexts[$index][$depthKey] ?? 0) + 1;
        } elseif ($char === '}') {
            $contexts[$index][$depthKey] = ($contexts[$index][$depthKey] ?? 0) - 1;
        }
    }

    /**
     * `>` in tag markup: closes a type argument (`<Foo<T>>`) or the tag itself; an opening tag that
     * does not self-close starts its children, a closing tag ends them.
     *
     * @param array<int, JsxContext> $contexts
     */
    public function closeTagOrTypeArgument(array &$contexts): void
    {
        $index = array_key_last($contexts);
        $context = $contexts[$index];
        if (($context['typeArgumentDepth'] ?? 0) > 0) {
            if (($context['lastNonSpace'] ?? '') !== '=') {
                $contexts[$index]['typeArgumentDepth']--;
            }

            return;
        }

        $closing = $context['closing'] ?? false;
        $selfClosing = ($context['lastNonSpace'] ?? '') === '/';
        array_pop($contexts);
        if ($closing) {
            if (($contexts[array_key_last($contexts)]['type'] ?? '') === 'children') {
                array_pop($contexts);
            }
        } elseif (!$selfClosing) {
            $contexts[] = ['type' => 'children', 'expressionDepth' => 0];
        }
    }

    /** A `<` at $offset opens a JSX tag (not a comparison or a generic arrow `<T,>(`). */
    public function startsTagAt(string $code, int $offset, string $codeHistory, bool $insideJsxExpression): bool
    {
        $next = $code[$offset + 1] ?? '';
        if ($next === '/' || $next === '>') {
            return $insideJsxExpression || $next === '>';
        }
        if (preg_match('/[A-Za-z_$]/', $next) !== 1) {
            return false;
        }
        if (preg_match(
            '/\G<[A-Za-z_$][\w$]*(?:(?:\s+extends\b[^>\r\n]*)|(?:\s*,\s*))>\s*\(/',
            $code,
            offset: $offset,
        ) === 1) {
            return false;
        }

        return TypeScriptExpressionContext::startsExpression(
            rtrim(TypeScriptExpressionContext::lookbehind($codeHistory, $code, $offset))
        );
    }

    /** @param array<int, JsxContext> $contexts */
    private function advanceTagMarkup(array &$contexts, string $char): void
    {
        if ($char === '{') {
            $contexts[array_key_last($contexts)]['braceDepth'] = 1;
        } elseif ($char === '>') {
            $this->closeTagOrTypeArgument($contexts);
        }
    }
}
