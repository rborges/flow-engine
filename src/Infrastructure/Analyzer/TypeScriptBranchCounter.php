<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Contracts\BranchComplexityCounter;
use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Node;

/**
 * Conta ramos de decisao no corpo de uma funcao, metodo ou arrow function TypeScript/JavaScript.
 *
 * O trecho do no e o que o TypeScriptParser registrou (`line` ate `metadata.endLine`), lido com o
 * mesmo lexer do parser (strings, texto de template, regex, comentarios e texto JSX nao sao codigo;
 * expressoes `${...}` e `{...}` de JSX sao). O corpo comeca depois da lista de parametros: no `=>`
 * de uma arrow function, ou no ultimo bloco `{...}` do trecho nos demais casos (o tipo de retorno
 * fica antes dele). Conta `if` (inclui `else if`), `for` (inclui for-in/of), `while` (inclui o do
 * do-while), `case` (nao `default`), `catch`, ternario `?` (nao `?.`, `??` nem o `?` de parametro
 * opcional), `&&`, `||` e `??`.
 */
final class TypeScriptBranchCounter implements BranchComplexityCounter
{
    /** Strings viram espacos no codigo lido, entao `case 'a':` e `? 'a' : b` tem espaco antes do `:`; `if:`/`x?:` nao. */
    private const KEYWORDS = '/(?<![\w$.])(?:if|for|while|case|catch)(?![\w$])(?!\??:)/';

    /** `?` ternario: nao e `??`, `?.` (salvo `?.5`) nem o `?` opcional de `x?:`, `x?,` ou `x?)`. */
    private const TERNARY = '/(?<!\?)\?(?!\?|\.(?!\d))(?![:,)])/';

    private const LOGICAL = '/&&|\|\||\?\?/';

    private readonly TypeScriptParser $parser;

    /** @var array<string, string[]|null> */
    private array $codeByFile = [];

    public function __construct(private readonly string $language = 'typescript')
    {
        $this->parser = new TypeScriptParser(new DefaultNodeFactory(), '', $language);
    }

    public function language(): string
    {
        return $this->language;
    }

    public function complexityOf(Node $node): ?int
    {
        $line = $node->line();
        $endLine = $node->metadata()['endLine'] ?? null;
        if ($line === null || $line < 1 || !is_int($endLine) || $endLine < $line) {
            return null;
        }

        $code = $this->codeOf($node->file());
        if ($code === null || !isset($code[$endLine - 1])) {
            return null;
        }

        $body = $this->bodyOf(implode("\n", array_slice($code, $line - 1, $endLine - $line + 1)));
        if ($body === null) {
            return null;
        }

        return 1
            + preg_match_all(self::KEYWORDS, $body)
            + preg_match_all(self::TERNARY, $body)
            + preg_match_all(self::LOGICAL, $body);
    }

    /** Corpo do no dentro do trecho declaracao..endLine, ou null sem lista de parametros. */
    private function bodyOf(string $span): ?string
    {
        $open = strpos($span, '(');
        if ($open === false) {
            return null;
        }
        $paramsEnd = $this->matchingClose($span, $open);
        if ($paramsEnd === null) {
            return null;
        }

        // Arrow function: `name = (...) =>`, `name = async (...) =>`, `name = <T,>(...) =>`.
        if (preg_match('/=\s*(?:async\b\s*)?(?:<.*>\s*)?$/', substr($span, 0, $open)) === 1) {
            $arrow = $this->topLevelArrow($span, $paramsEnd + 1);
            if ($arrow !== null) {
                $rest = substr($span, $arrow + 2);
                $brace = strlen($rest) - strlen(ltrim($rest));
                if (($rest[$brace] ?? '') === '{') {
                    $close = $this->matchingClose($rest, $brace);
                    return substr($rest, $brace, $close === null ? null : $close - $brace + 1);
                }

                return $rest;
            }
        }

        return $this->lastTopLevelBlock($span, $paramsEnd + 1);
    }

    private function topLevelArrow(string $span, int $from): ?int
    {
        $depth = 0;
        for ($i = $from, $length = strlen($span); $i < $length; $i++) {
            $char = $span[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
            } elseif ($depth === 0 && $char === '=' && ($span[$i + 1] ?? '') === '>') {
                return $i;
            }
        }

        return null;
    }

    /** Ultimo bloco `{...}` fora de parenteses e colchetes; vazio quando nao ha corpo (overload, abstrato). */
    private function lastTopLevelBlock(string $span, int $from): string
    {
        $body = '';
        $depth = 0;
        for ($i = $from, $length = strlen($span); $i < $length; $i++) {
            $char = $span[$i];
            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth--;
            } elseif ($char === '{' && $depth === 0) {
                $close = $this->matchingClose($span, $i) ?? $length - 1;
                $body = substr($span, $i, $close - $i + 1);
                $i = $close;
            }
        }

        return $body;
    }

    private function matchingClose(string $text, int $openAt): ?int
    {
        $depth = 0;
        for ($i = $openAt, $length = strlen($text); $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /** @return string[]|null */
    private function codeOf(string $file): ?array
    {
        if (!array_key_exists($file, $this->codeByFile)) {
            $this->codeByFile[$file] = $this->parser->codeLines($file);
        }

        return $this->codeByFile[$file];
    }
}
