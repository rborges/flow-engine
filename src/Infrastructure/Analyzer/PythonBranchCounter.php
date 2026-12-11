<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Contracts\BranchComplexityCounter;
use FlowEngine\Domain\Flow\Node;

/**
 * Conta ramos de decisao no corpo de uma funcao/metodo Python a partir do codigo-fonte.
 *
 * O no Python so traz o arquivo e a linha do `def`; o fim do corpo e descoberto pela
 * indentacao (primeira linha nao vazia com indentacao <= a do `def`). Conta `if`, `elif`,
 * `for` e `while` de instrucao, `except`, `and`, `or`, ternario `x if c else y` e filtro `if`
 * de compreensao (todos aparecem como a palavra `if`). Strings (incluindo triple-quoted e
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
        $inHeader = true;
        $total = count($lines);

        for ($i = $headerIdx; $i < $total; $i++) {
            $raw = $lines[$i];

            if ($tripleQuote === null && !$inHeader && trim($raw) !== '' && $this->indentOf($raw) <= $headerIndent) {
                break;
            }

            $code = $this->stripStringsAndComments($raw, $tripleQuote);

            if ($inHeader) {
                $bracketDepth += substr_count($code, '(') + substr_count($code, '[') + substr_count($code, '{')
                    - substr_count($code, ')') - substr_count($code, ']') - substr_count($code, '}');
                if ($bracketDepth > 0 || !str_contains($code, ':')) {
                    continue;
                }
                $inHeader = false;
                // One-liner (`def f(x): return x if x else 0`): the body shares the header line.
                $code = $this->headerTail($code);
            }

            $count += $this->branchesIn($code);
        }

        return 1 + $count;
    }

    /** Texto depois do `:` que fecha o cabecalho (a anotacao de retorno vem antes dele). */
    private function headerTail(string $code): string
    {
        // Last top-level colon closes the header; annotations like `-> dict[str, int]:` end with it.
        $depth = 0;
        $closing = null;
        $length = strlen($code);
        for ($i = 0; $i < $length; $i++) {
            $char = $code[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
            } elseif ($char === ':' && $depth <= 0) {
                $closing = $i;
            }
        }

        return $closing === null ? '' : substr($code, $closing + 1);
    }

    private function branchesIn(string $code): int
    {
        $trimmed = ltrim($code);
        $count = 0;

        $count += preg_match_all('/\b(?:if|elif|except|and|or)\b/', $code);

        if (preg_match('/^(?:async\s+)?(?:for|while)\b/', $trimmed) === 1) {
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
