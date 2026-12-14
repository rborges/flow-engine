<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Contracts\BranchComplexityCounter;
use FlowEngine\Domain\Flow\Node;

/**
 * Conta ramos de decisao no corpo de uma funcao/metodo Python a partir do codigo-fonte.
 *
 * O no Python so traz o arquivo e a linha do `def`; o fim do corpo e descoberto pela
 * indentacao (primeira linha de codigo com indentacao <= a do `def`; linhas em branco, so de
 * comentario e continuacoes dentro de ()[]{} ou apos `\` nao encerram o corpo). Conta `if`, `elif`,
 * `for` e `while` de instrucao, `case` de `match` (exceto `case _:`), `except`, `and`, `or`,
 * ternario `x if c else y` e filtro `if` de compreensao (todos aparecem como a palavra `if`). Strings (incluindo triple-quoted e
 * docstrings) e comentarios sao ignorados.
 */
final class PythonBranchCounter implements BranchComplexityCounter
{
    /** @var array<string, string[]|null> */
    private array $linesByFile = [];

    public function language(): string
    {
        return 'python';
    }

    public function complexityOf(Node $node): ?int
    {
        $line = $node->line();
        if ($line === null || $line < 1) {
            return null;
        }

        $lines = $this->linesOf($node->file());
        if ($lines === null || !isset($lines[$line - 1])) {
            return null;
        }

        return $this->complexityFromLines($lines, $line - 1);
    }

    /**
     * Complexidade do bloco que comeca em `$lines[$headerIdx]` (cabecalho def/if __main__).
     *
     * @param string[] $lines
     */
    public function complexityFromLines(array $lines, int $headerIdx): ?int
    {
        $header = trim($lines[$headerIdx]);
        if (preg_match('/^(?:async\s+def\s|def\s|if\s+__name__\b)/', $header) !== 1) {
            return null;
        }

        $headerIndent = $this->indentOf($lines[$headerIdx]);
        $count = 0;
        $tripleQuote = null;
        $bracketDepth = 0;
        $continuesLine = false;
        $inHeader = true;
        $total = count($lines);

        for ($i = $headerIdx; $i < $total; $i++) {
            $raw = $lines[$i];
            $trimmed = trim($raw);

            // Fim do corpo: linha de codigo (nao vazia, nao so comentario) com indentacao <= a do
            // `def`, fora de string, de parenteses/colchetes abertos e de continuacao com `\`.
            if (
                !$inHeader && $tripleQuote === null && $bracketDepth <= 0 && !$continuesLine
                && $trimmed !== '' && !str_starts_with($trimmed, '#')
                && $this->indentOf($raw) <= $headerIndent
            ) {
                break;
            }

            $code = $this->stripStringsAndComments($raw, $tripleQuote);
            $depthBefore = $bracketDepth;
            // A line inside open brackets or after `\` continues a statement: its `for` is a comprehension's.
            $isStatementStart = $depthBefore <= 0 && !$continuesLine;
            $bracketDepth += $this->bracketDelta($code);
            $continuesLine = str_ends_with(rtrim($code), '\\');

            if ($inHeader) {
                $tail = $this->headerTail($code, $depthBefore);
                if ($tail === null) {
                    continue;
                }
                $inHeader = false;
                // One-liner (`def f(x): return x if x else 0`): the body shares the header line.
                $code = $tail;
                $isStatementStart = true;
            }

            $count += $this->branchesIn($code, $isStatementStart);
        }

        return 1 + $count;
    }

    private function bracketDelta(string $code): int
    {
        return substr_count($code, '(') + substr_count($code, '[') + substr_count($code, '{')
            - substr_count($code, ')') - substr_count($code, ']') - substr_count($code, '}');
    }

    /**
     * Texto depois do `:` que fecha o cabecalho, ou null se esta linha ainda nao o fecha.
     * E o primeiro `:` fora de colchetes (a anotacao de retorno e os defaults ficam entre
     * colchetes ou antes dele); o que vier depois, inclusive outro `:` de lambda, e corpo.
     */
    private function headerTail(string $code, int $depth): ?string
    {
        $length = strlen($code);
        for ($i = 0; $i < $length; $i++) {
            $char = $code[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
            } elseif ($char === ':' && $depth <= 0) {
                return substr($code, $i + 1);
            }
        }

        return null;
    }

    private function branchesIn(string $code, bool $isStatementStart = true): int
    {
        $trimmed = ltrim($code);
        $count = 0;

        $count += preg_match_all('/\b(?:if|elif|except|and|or)\b/', $code);

        if (!$isStatementStart) {
            return $count;
        }

        if (preg_match('/^(?:async\s+)?(?:for|while)\b/', $trimmed) === 1) {
            $count++;
        }

        // `match`/`case` (soft keywords): cada `case` e um ramo, menos o curinga `case _:`.
        if (
            preg_match('/^case\s+[^\s=.,)\]]/', $trimmed) === 1
            && str_contains($trimmed, ':')
            && preg_match('/^case\s+_\s*:/', $trimmed) !== 1
        ) {
            $count++;
        }

        return $count;
    }

    private function indentOf(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, " \t"));
    }

    /**
     * Remove strings e comentarios de uma linha, preservando o estado de triple-quote entre linhas.
     */
    private function stripStringsAndComments(string $line, ?string &$tripleQuote): string
    {
        $out = '';
        $length = strlen($line);
        $i = 0;

        while ($i < $length) {
            if ($tripleQuote !== null) {
                $end = strpos($line, $tripleQuote, $i);
                if ($end === false) {
                    return $out;
                }
                $i = $end + 3;
                $tripleQuote = null;
                continue;
            }

            $char = $line[$i];

            if ($char === '#') {
                break;
            }

            if ($char === '"' || $char === "'") {
                $triple = str_repeat($char, 3);
                if (substr($line, $i, 3) === $triple) {
                    $tripleQuote = $triple;
                    $i += 3;
                    continue;
                }

                $i++;
                while ($i < $length && $line[$i] !== $char) {
                    $i += $line[$i] === '\\' ? 2 : 1;
                }
                $i++;
                $out .= ' ';
                continue;
            }

            $out .= $char;
            $i++;
        }

        return $out;
    }

    /** @return string[]|null */
    private function linesOf(string $file): ?array
    {
        if (!array_key_exists($file, $this->linesByFile)) {
            $content = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
            $this->linesByFile[$file] = $content === false ? null : preg_split('/\R/', $content);
        }

        return $this->linesByFile[$file];
    }
}
