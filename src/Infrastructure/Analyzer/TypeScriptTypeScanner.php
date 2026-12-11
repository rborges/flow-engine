<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer;

/**
 * Leitura de anotações de tipo em TypeScript, só o necessário para tipar o receptor de uma
 * chamada: parâmetros (inclusive propriedades declaradas no construtor), propriedades
 * tipadas e variáveis locais com tipo explícito ou `new X()`.
 *
 * Trabalha sobre o código estrutural (strings e comentários já mascarados). Retorna o nome
 * do tipo (`UserService`, `string`, `Array`) ou null quando o tipo não é um nome simples
 * (union de classes, função, objeto literal, ausente): null significa "não sei", nunca
 * um palpite.
 */
final class TypeScriptTypeScanner
{
    private const ARROW_PLACEHOLDER = "\x01\x01";
    private const PARAMETER_MODIFIER = '/^(?:(?:public|private|protected|readonly|override)\s+)+/';
    private const NULLISH = ['null', 'undefined', ''];

    /**
     * Parâmetros da primeira lista `( ... )` do texto.
     *
     * @return array<int, array{name: string, type: ?string, promoted: bool}>
     */
    public static function parameters(string $signature): array
    {
        $signature = str_replace('=>', self::ARROW_PLACEHOLDER, $signature);
        $open = strpos($signature, '(');
        if ($open === false) {
            return [];
        }

        $parameters = [];
        foreach (self::splitTopLevel(self::balancedContent($signature, $open), ',') as $raw) {
            $parameter = self::parameter($raw);
            if ($parameter !== null) {
                $parameters[] = $parameter;
            }
        }

        return $parameters;
    }

    /**
     * Texto da assinatura: do início até o `{` do corpo ou o `=>` de uma arrow function,
     * fora de parênteses e de genéricos.
     *
     * @param array<int, string> $structuralByLine número da linha (1-based) => código estrutural
     */
    public static function signatureText(array $structuralByLine, int $fromLine, int $toLine): string
    {
        $text = '';
        for ($line = $fromLine; $line <= $toLine; $line++) {
            $text .= ($structuralByLine[$line] ?? '') . "\n";
        }
        $text = str_replace('=>', self::ARROW_PLACEHOLDER, $text);

        $depth = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '(' || $char === '<' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === '>' || $char === ']') {
                $depth--;
            } elseif ($depth <= 0 && ($char === '{' || $char === self::ARROW_PLACEHOLDER[0])) {
                return substr($text, 0, $i);
            }
        }

        return $text;
    }

    /**
     * Variáveis locais tipadas: `const x: Foo = ...` e `const x = new Foo(...)`.
     * Nome declarado duas vezes com tipos diferentes vira null (ambíguo).
     *
     * @return array<string, ?string>
     */
    public static function localVariables(string $body): array
    {
        $types = [];
        $declare = static function (string $name, ?string $type) use (&$types): void {
            $types[$name] = array_key_exists($name, $types) && $types[$name] !== $type ? null : $type;
        };

        if (preg_match_all('/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*!?\s*:\s*/', $body, $typed, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($typed as $match) {
                $declare($match[1][0], self::annotation(substr($body, $match[0][1] + strlen($match[0][0]))));
            }
        }

        if (preg_match_all('/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*new\s+([A-Za-z_$][\w$]*)\s*[(<]/', $body, $created, PREG_SET_ORDER)) {
            foreach ($created as $match) {
                $declare($match[1], $match[2]);
            }
        }

        return $types;
    }

    /**
     * Propriedade de classe tipada numa linha de membro: `private svc: UserService;`.
     *
     * @return array{name: string, type: ?string}|null
     */
    public static function typedProperty(string $memberLine): ?array
    {
        $pattern = '/^\s*(?:@[A-Za-z_$][\w$.]*(?:\([^)]*\))?\s+)*(?:(?:public|private|protected|readonly|static|declare|override|abstract|accessor)\s+)*'
            . '([A-Za-z_$][\w$]*)\s*[!?]?\s*:(?!:)\s*(.*)$/s';
        if (!preg_match($pattern, $memberLine, $match)) {
            return null;
        }

        return ['name' => $match[1], 'type' => self::annotation($match[2])];
    }

    /**
     * Nome do tipo de uma anotação, lida do início de $text até o terminador (`,` `;` `=` `)` `{`).
     */
    public static function annotation(string $text): ?string
    {
        $text = str_replace('=>', self::ARROW_PLACEHOLDER, $text);
        $buffer = '';
        $depth = 0;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($depth === 0 && in_array($char, [',', ';', '=', ')', '{', ']', '}'], true)) {
                break;
            }
            if ($char === '<' || $char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === '>' || $char === ')' || $char === ']') {
                $depth--;
            }
            $buffer .= $char;
        }

        if (str_contains($buffer, self::ARROW_PLACEHOLDER[0])) {
            return null;
        }

        $parts = array_values(array_filter(
            array_map('trim', self::splitTopLevel($buffer, '|')),
            static fn(string $part): bool => !in_array($part, self::NULLISH, true)
        ));
        if (count($parts) !== 1) {
            return null;
        }

        $type = trim((string) preg_replace('/^readonly\s+/', '', $parts[0]));
        if (str_ends_with($type, '[]')) {
            return 'Array';
        }

        return preg_match('/^([A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*)\s*(?:<.*>)?$/s', $type, $match) === 1
            ? $match[1]
            : null;
    }

    /**
     * @return array{name: string, type: ?string, promoted: bool}|null
     */
    private static function parameter(string $raw): ?array
    {
        $raw = trim((string) preg_replace('/@[A-Za-z_$][\w$.]*(?:\((?:[^()]|\([^()]*\))*\))?/', '', $raw));
        $promoted = preg_match(self::PARAMETER_MODIFIER, $raw) === 1;
        $raw = ltrim((string) preg_replace(self::PARAMETER_MODIFIER, '', $raw), '. ');

        if (!preg_match('/^([A-Za-z_$][\w$]*)\s*[!?]?\s*(?::(.*))?$/s', self::beforeDefault($raw), $match)) {
            return null;
        }

        return [
            'name'     => $match[1],
            'type'     => isset($match[2]) ? self::annotation($match[2]) : null,
            'promoted' => $promoted,
        ];
    }

    private static function beforeDefault(string $parameter): string
    {
        $parameter = str_replace('=>', self::ARROW_PLACEHOLDER, $parameter);

        return str_replace(self::ARROW_PLACEHOLDER, '=>', self::splitTopLevel($parameter, '=')[0]);
    }

    private static function balancedContent(string $text, int $open): string
    {
        $depth = 0;
        $length = strlen($text);
        for ($i = $open; $i < $length; $i++) {
            if ($text[$i] === '(') {
                $depth++;
            } elseif ($text[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, $open + 1, $i - $open - 1);
                }
            }
        }

        return substr($text, $open + 1);
    }

    /**
     * @return string[]
     */
    private static function splitTopLevel(string $text, string $separator): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '(' || $char === '[' || $char === '{' || $char === '<') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}' || $char === '>') {
                $depth--;
            }
            if ($char === $separator && $depth === 0) {
                $parts[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        $parts[] = $buffer;

        return $parts;
    }
}
