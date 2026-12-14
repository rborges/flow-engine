<?php

namespace FlowEngine\Infrastructure\Analyzer;

/**
 * Finds declarations whose assigned value is itself an arrow function (`const f = (x) => ...`,
 * `handler = async <T>(v: T): Promise<T> => ...`). The arrow must appear after the outer parameter
 * list closes; this rejects ordinary multiline expressions that merely contain a nested callback.
 */
final class TypeScriptArrowDetector
{
    private const CANDIDATE = '/^(?:(?:export|public|private|protected|readonly|static|abstract|override|declare|accessor)\s+)*'
        . '(?:(?:const|let|var)\s+)?[A-Za-z_$][\w$]*\s*=\s*(?:async\s*)?[(<]/';

    private const ARROW = 'arrow';
    private const STOP = 'stop';

    public function __construct(private readonly TypeScriptLexicalScanner $scanner)
    {
    }

    /**
     * @param string[] $lines
     * @return array<int, int> Declaration line => outer arrow line.
     */
    public function declarationStarts(array $lines): array
    {
        $starts = [];
        for ($start = 0, $lineCount = count($lines); $start < $lineCount; $start++) {
            if (!preg_match(self::CANDIDATE, trim($lines[$start]))
                || !$this->isDisambiguatedTsxGenericArrowCandidate($lines, $start)
            ) {
                continue;
            }

            $arrowLine = $this->outerArrowLine($lines, $start);
            if ($arrowLine !== null) {
                $starts[$start + 1] = $arrowLine;
            }
        }

        return $starts;
    }

    /**
     * Line (1-based) of the arrow of the value assigned on line $start, or null when the value is not an arrow function.
     *
     * @param string[] $lines
     */
    private function outerArrowLine(array $lines, int $start): ?int
    {
        $state = $this->scanner->newState();
        $scan = [
            'parentheses' => 0,
            'braces' => 0,
            'brackets' => 0,
            'angles' => 0,
            'trackAngles' => false,
            'awaitingParameters' => false,
            'parameterListStarted' => false,
            'parameterListClosed' => false,
            'returnTypeStarted' => false,
        ];

        for ($idx = $start, $lineCount = count($lines); $idx < $lineCount; $idx++) {
            $code = $this->scanner->structuralCode($lines[$idx], $state, $idx === $start);
            if ($idx === $start) {
                $equals = strpos($code, '=');
                $code = $equals === false ? '' : substr($code, $equals + 1);
                $scan['trackAngles'] = str_starts_with(ltrim($code), '<');
            }

            $verdict = $this->scanValueLine($code, $scan);
            if ($verdict !== null) {
                return $verdict === self::ARROW ? $idx + 1 : null;
            }
        }

        return null;
    }

    /**
     * @param array<string, int|bool> $scan
     * @return self::ARROW|self::STOP|null null to continue on the next line
     */
    private function scanValueLine(string $code, array &$scan): ?string
    {
        for ($offset = 0, $length = strlen($code); $offset < $length; $offset++) {
            $verdict = $this->scanValueCharacter($code, $offset, $scan);
            if ($verdict !== null) {
                return $verdict;
            }
        }

        return null;
    }

    /**
     * @param array<string, int|bool> $scan
     * @return self::ARROW|self::STOP|null
     */
    private function scanValueCharacter(string $code, int &$offset, array &$scan): ?string
    {
        $char = $code[$offset];
        $arrow = $char === '=' && ($code[$offset + 1] ?? '') === '>';
        $balanced = $this->isBalanced($scan);

        if ($this->endsAfterParameters($char, $arrow, $balanced, $scan)) {
            return self::STOP;
        }
        if ($arrow && $balanced && $scan['parameterListClosed']) {
            return self::ARROW;
        }
        if ($arrow) {
            $offset++;

            return null;
        }
        if ($this->missesParameterList($char, $scan)) {
            return self::STOP;
        }

        $this->trackDelimiters($char, $scan);

        return $char === ';' && $scan['parentheses'] === 0 && $scan['braces'] === 0 && $scan['brackets'] === 0
            ? self::STOP
            : null;
    }

    /** @param array<string, int|bool> $scan */
    private function isBalanced(array $scan): bool
    {
        return $scan['parentheses'] === 0 && $scan['braces'] === 0 && $scan['brackets'] === 0 && $scan['angles'] === 0;
    }

    /**
     * After the parameter list only a return type (`:`) or the arrow may follow; anything else ends the scan.
     *
     * @param array<string, int|bool> $scan
     */
    private function endsAfterParameters(string $char, bool $arrow, bool $balanced, array &$scan): bool
    {
        if (!$scan['parameterListClosed'] || $scan['returnTypeStarted'] || !$balanced || ctype_space($char) || $arrow) {
            return false;
        }
        if ($char !== ':') {
            return true;
        }
        $scan['returnTypeStarted'] = true;

        return false;
    }

    /**
     * After type parameters `<T>` the parameter list must follow.
     *
     * @param array<string, int|bool> $scan
     */
    private function missesParameterList(string $char, array &$scan): bool
    {
        if (!$scan['awaitingParameters'] || ctype_space($char)) {
            return false;
        }
        if ($char !== '(') {
            return true;
        }
        $scan['awaitingParameters'] = false;

        return false;
    }

    /** @param array<string, int|bool> $scan */
    private function trackDelimiters(string $char, array &$scan): void
    {
        if (!$scan['trackAngles'] && $char === '(' && $scan['parentheses'] === 0 && !$scan['parameterListStarted']) {
            $scan['parameterListStarted'] = true;
        }

        match ($char) {
            '(' => $scan['parentheses']++,
            ')' => $scan['parentheses'] = max(0, $scan['parentheses'] - 1),
            '{' => $scan['braces']++,
            '}' => $scan['braces'] = max(0, $scan['braces'] - 1),
            '[' => $scan['brackets']++,
            ']' => $scan['brackets'] = max(0, $scan['brackets'] - 1),
            default => null,
        };
        if ($scan['trackAngles'] && $char === '<') {
            $scan['angles']++;
        } elseif ($scan['trackAngles'] && $char === '>') {
            $scan['angles'] = max(0, $scan['angles'] - 1);
            if ($scan['angles'] === 0) {
                $scan['trackAngles'] = false;
                $scan['awaitingParameters'] = true;
            }
        }
        if ($scan['parameterListStarted'] && $char === ')' && $scan['parentheses'] === 0) {
            $scan['parameterListClosed'] = true;
        }
    }

    /** @param string[] $lines */
    private function isDisambiguatedTsxGenericArrowCandidate(array $lines, int $start): bool
    {
        if (!$this->scanner->jsxSyntax()) {
            return true;
        }

        $candidate = implode("\n", array_slice($lines, $start, 64));
        $equals = strpos($candidate, '=');
        if ($equals === false) {
            return false;
        }

        $value = ltrim(substr($candidate, $equals + 1));
        $value = preg_replace('/\/\*[\s\S]*?\*\/|\/\/[^\r\n]*/', ' ', $value) ?? $value;
        $value = ltrim($value);
        if (preg_match('/^async\b/', $value) === 1) {
            $value = ltrim(substr($value, strlen('async')));
        }
        if (!str_starts_with($value, '<')) {
            return true;
        }

        return preg_match(
            '/^<\s*(?:(?:const|in|out)\s+)*[A-Za-z_$][\w$]*\s*(?:,|\bextends\b\s++(?![>=]|\{\s*\.\.\.)|=)/',
            $value,
        ) === 1;
    }
}
