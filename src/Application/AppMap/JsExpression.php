<?php

namespace FlowEngine\Application\AppMap;

/**
 * Leitura de expressões em código JS/TS já sem comentários: texto literal, valor de constante e propriedade de objeto.
 */
final class JsExpression
{
    public const IDENTIFIER = '[A-Za-z_$][\w$]*';

    private const MAX_EXPRESSION = 5000;

    /** Texto de uma string ou template, com cada `${...}` como `$runtime`; null para outra expressão. */
    public static function literal(string $expression, string $runtime): ?string
    {
        $plain = SourceCalls::string($expression);
        if ($plain !== null || preg_match('/^`[^`]*`$/s', $expression) !== 1) {
            return $plain;
        }

        $text = '';
        $inner = substr($expression, 1, -1);
        for ($i = 0, $length = strlen($inner); $i < $length; $i++) {
            if ($inner[$i] === '$' && ($inner[$i + 1] ?? '') === '{') {
                $close = SourceCalls::closing($inner, $i + 1);
                if ($close === null) {
                    return null;
                }
                $text .= $runtime;
                $i = $close;
                continue;
            }
            $text .= $inner[$i];
        }

        return $text;
    }

    /**
     * Quantas vezes o arquivo declara o nome, como variável ou parâmetro. Sem análise de escopo, só o nome
     * declarado uma vez tem valor conhecido.
     */
    public static function declarations(string $name, string $content): int
    {
        $id = '(?<![\w$.])' . preg_quote($name, '/') . '(?![\w$])';
        $masked = SourceCalls::maskStrings($content);
        $count = (int) preg_match_all('/(?<![\w$.])(?:const|let|var)\s+' . $id . '/', $masked);
        $count += (int) preg_match_all('/' . $id . '\s*=>/', $masked);

        preg_match_all('/(?<![\w$.])(?:const|let|var)\s+[{\[]/', $masked, $patterns, PREG_OFFSET_CAPTURE);
        foreach ($patterns[0] as [$text, $offset]) {
            $open = $offset + strlen($text) - 1;
            $close = SourceCalls::closing($masked, $open);
            // Em `{ api: other }` o nome criado é `other`.
            if ($close !== null && preg_match('/' . $id . '\s*(?:[,=}\]]|$)/', substr($masked, $open + 1, $close - $open - 1)) === 1) {
                $count++;
            }
        }

        foreach (self::parameterLists($masked) as $parameters) {
            // `(client = api)` usa o nome, não o declara.
            if (preg_match('/(?<!=)(?<!=\s)' . $id . '\s*\??\s*(?:[:,=}\]]|$)/', $parameters) === 1) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Conteúdo dos parênteses seguidos de `=>` ou `{`, menos os de `if (...) {` e parecidos.
     *
     * @return string[]
     */
    private static function parameterLists(string $masked): array
    {
        $lists = [];
        $opened = [];
        preg_match_all('/[()]/', $masked, $parentheses, PREG_OFFSET_CAPTURE);
        foreach ($parentheses[0] as [$char, $offset]) {
            if ($char === '(') {
                $opened[] = $offset;
                continue;
            }
            $open = array_pop($opened);
            if ($open !== null && preg_match('/\G\)\s*(?::[^={};()]+)?(?:=>|\{)/', $masked, $m, 0, $offset) === 1
                && preg_match('/(?<![\w$.])(?:if|for|while|switch|with|await)\s*$/', substr($masked, max(0, $open - 20), min(20, $open))) !== 1
            ) {
                $lists[] = substr($masked, $open + 1, $offset - $open - 1);
            }
        }

        return $lists;
    }

    /**
     * Expressão atribuída a `const name = ...`, quando é a única declaração do nome no arquivo. Para quem lê o nome
     * fora de qualquer função (`$isModuleScope`), vale a constante do começo da linha, mesmo com outras dentro de funções.
     */
    public static function constant(string $name, string $content, bool $isModuleScope = false): ?string
    {
        if (preg_match('/^' . self::IDENTIFIER . '$/', $name) !== 1
        ) {
            return null;
        }
        if ($isModuleScope && preg_match('/^(?:export\s+)?const\s+' . preg_quote($name, '/') . '\s*(?::[^=;]+)?=(?!=)\s*/m', $content, $m, PREG_OFFSET_CAPTURE) === 1) {
            return self::expressionAt($content, $m[0][1] + strlen($m[0][0]));
        }
        if (self::declarations($name, $content) !== 1
            || preg_match('/(?<![\w$.])const\s+' . preg_quote($name, '/') . '\s*(?::[^=;]+)?=(?!=)\s*/', $content, $m, PREG_OFFSET_CAPTURE) !== 1
        ) {
            return null;
        }

        return self::expressionAt($content, $m[0][1] + strlen($m[0][0]));
    }

    /** Valor da propriedade do objeto literal, ou do objeto que a constante guarda; `{ baseURL }` dá o próprio nome. */
    public static function property(string $object, string $property, string $content, bool $isModuleScope = false): ?string
    {
        if (!str_starts_with($object, '{')) {
            $object = self::constant($object, $content, $isModuleScope) ?? '';
        }
        $close = str_starts_with($object, '{') ? SourceCalls::closing($object, 0) : null;
        if ($close === null) {
            return null;
        }
        foreach (SourceCalls::split(substr($object, 1, $close - 1)) as $entry) {
            if ($entry === $property) {
                return $property;
            }
            if (preg_match('/^["\']?' . preg_quote($property, '/') . '["\']?\s*:\s*(.+)$/s', $entry, $m) === 1) {
                return trim($m[1]);
            }
        }

        return null;
    }

    /** Até o `;`, a `,` ou a quebra de linha que encerra a expressão. */
    private static function expressionAt(string $content, int $start): string
    {
        $masked = SourceCalls::maskStrings(substr($content, $start, self::MAX_EXPRESSION));
        $depth = 0;
        for ($i = 0, $length = strlen($masked); $i < $length; $i++) {
            $char = $masked[$i];
            if (in_array($char, ['(', '[', '{'], true)) {
                $depth++;
                continue;
            }
            if (in_array($char, [')', ']', '}'], true)) {
                if (--$depth < 0) {
                    break;
                }
                continue;
            }
            if ($depth !== 0) {
                continue;
            }
            $endsLine = $char === "\n" && preg_match('/(?:^|[=?:+]|\|\||&&)\s*$/', substr($masked, 0, $i)) !== 1
                && preg_match('/^\s*(?:[?:.+]|\|\||&&|as\b)/', substr($masked, $i, 200)) !== 1;
            if ($char === ';' || $char === ',' || $endsLine) {
                break;
            }
        }

        return trim(substr($content, $start, $i));
    }
}
