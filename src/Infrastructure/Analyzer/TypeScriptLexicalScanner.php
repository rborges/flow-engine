<?php

namespace FlowEngine\Infrastructure\Analyzer;

/**
 * Hand-written lexer of TypeScript/JavaScript, one line at a time: the structural code of a line
 * keeps the offsets and blanks what cannot change the block depth or hold a call (comments, string
 * literals, template text, regex literals, JSX attribute values), keeps `${...}` and JSX `{...}`
 * expressions, and records generic parameter lists and which `{` opened a body. The state array
 * carries what spans lines (block comments, templates, braces, JSX contexts); copy it to look ahead.
 *
 * @phpstan-import-type JsxContext from TypeScriptJsxTracker
 * @phpstan-type LexicalState array{
 *     blockComment: bool,
 *     quote: string|null,
 *     escaped: bool,
 *     regex: bool,
 *     regexClass: bool,
 *     templateStack: array<int, int|null>,
 *     templateEscaped: bool,
 *     templateDelimiterSeen: bool,
 *     genericDepth: int,
 *     genericOffsets: int[],
 *     braceKinds: string[],
 *     braceScopes: string[],
 *     lastClosedBraceKind: string|null,
 *     lastOpenedBraceIsBody: bool,
 *     openedBodyCount: int,
 *     previousCode: string,
 *     jsxContexts: array<int, JsxContext>,
 *     jsxCodeHistory: string
 * }
 */
final class TypeScriptLexicalScanner
{
    private const NON_METHOD_NAMES = ['if', 'for', 'while', 'switch', 'return', 'const', 'let', 'var', 'new', 'throw', 'catch', 'try'];

    private readonly TypeScriptJsxTracker $jsx;

    public function __construct(private readonly bool $jsxSyntax)
    {
        $this->jsx = new TypeScriptJsxTracker();
    }

    public function jsxSyntax(): bool
    {
        return $this->jsxSyntax;
    }

    /** @return LexicalState */
    public function newState(): array
    {
        return [
            'blockComment' => false,
            'quote' => null,
            'escaped' => false,
            'regex' => false,
            'regexClass' => false,
            'templateStack' => [],
            'templateEscaped' => false,
            'templateDelimiterSeen' => false,
            'genericDepth' => 0,
            'genericOffsets' => [],
            'braceKinds' => [],
            'braceScopes' => [],
            'lastClosedBraceKind' => null,
            'lastOpenedBraceIsBody' => false,
            'openedBodyCount' => 0,
            'previousCode' => '',
            'jsxContexts' => [['type' => 'code']],
            'jsxCodeHistory' => '',
        ];
    }

    /**
     * Removes lexical trivia whose braces do not change JavaScript/TypeScript block depth.
     *
     * @param LexicalState $state
     */
    public function structuralCode(string $line, array &$state, bool $assignmentStartsArrow = false): string
    {
        $code = '';
        $state['lastOpenedBraceIsBody'] = false;
        $state['openedBodyCount'] = 0;
        $state['templateDelimiterSeen'] = false;
        $state['genericOffsets'] = [];
        for ($index = 0, $length = strlen($line); $index < $length; $index++) {
            if (!$this->scanCharacter($line, $index, $state, $code, $assignmentStartsArrow)) {
                break;
            }
        }
        $this->endLine($state, $code);

        return $code;
    }

    /**
     * The structural line prefixed with a backtick marker when a template literal opened or closed on it.
     *
     * @param array{templateDelimiterSeen: bool} $state
     */
    public static function withTemplateMarker(string $structuralLine, array $state): string
    {
        if (!$state['templateDelimiterSeen']) {
            return $structuralLine;
        }

        return '` ' . $structuralLine;
    }

    /**
     * The next non-blank structural line from $startIndex, lexed from a copy of $state.
     *
     * @param string[] $lines
     * @param LexicalState $state
     */
    public function nextStructuralLine(array $lines, int $startIndex, array $state): ?string
    {
        for ($idx = $startIndex, $count = count($lines); $idx < $count; $idx++) {
            $structural = $this->structuralCode($lines[$idx], $state);
            $structural = trim(self::withTemplateMarker($structural, $state));
            if ($structural !== '') {
                return $structural;
            }
        }

        return null;
    }

    /**
     * One character into $code; false once the rest of the line is a `//` comment.
     *
     * @param LexicalState $state
     */
    private function scanCharacter(string $line, int &$index, array &$state, string &$code, bool $assignmentStartsArrow): bool
    {
        $char = $line[$index];
        $next = $line[$index + 1] ?? '';

        if ($this->continueLiteral($char, $next, $state, $code, $index)) {
            return true;
        }

        $inJsxText = $this->jsxSyntax && $this->jsx->isText($state['jsxContexts']);
        if ($inJsxText && $this->jsx->scanText($state['jsxContexts'], $char, $next)) {
            $code .= $char;
            return true;
        }

        $inJsxTagMarkup = $this->jsxSyntax && $this->jsx->isTagMarkup($state['jsxContexts']);
        $markup = $inJsxTagMarkup ? $this->jsx->scanTagMarkup($state['jsxContexts'], $char) : null;
        if ($markup !== null) {
            $code .= $markup;
            return true;
        }

        if ($char === '/' && $next === '/') {
            $code .= str_repeat(' ', strlen($line) - $index);
            return false;
        }

        if ($this->startLiteral($char, $next, $state, $code, $index)
            || $this->closesTemplateExpression($char, $state, $code)
            || ($char === '/' && $this->scanSlash($next, $state, $code))
        ) {
            return true;
        }

        $this->scanCode($line, $index, $state, $code, $assignmentStartsArrow, $inJsxText, $inJsxTagMarkup);

        return true;
    }

    /**
     * Inside a comment, a string, template text, a regex literal or a JSX attribute value: blanked.
     *
     * @param LexicalState $state
     */
    private function continueLiteral(string $char, string $next, array &$state, string &$code, int &$index): bool
    {
        if ($state['blockComment']) {
            $this->continueBlockComment($char, $next, $state, $code, $index);
        } elseif ($state['quote'] !== null) {
            $this->continueQuote($char, $state);
        } elseif ($this->inTemplateText($state)) {
            $this->continueTemplateText($char, $next, $state, $code, $index);
        } elseif ($state['regex']) {
            $this->continueRegex($char, $state);
        } elseif (!$this->jsxSyntax || !$this->jsx->continueAttributeValue($state['jsxContexts'], $char)) {
            return false;
        }

        $code .= ' ';

        return true;
    }

    /** @param LexicalState $state */
    private function continueBlockComment(string $char, string $next, array &$state, string &$code, int &$index): void
    {
        if ($char === '*' && $next === '/') {
            $code .= ' ';
            $state['blockComment'] = false;
            $index++;
        }
    }

    /** @param LexicalState $state */
    private function continueQuote(string $char, array &$state): void
    {
        if ($state['escaped']) {
            $state['escaped'] = false;
        } elseif ($char === '\\') {
            $state['escaped'] = true;
        } elseif ($char === $state['quote']) {
            $state['quote'] = null;
        }
    }

    /** @param LexicalState $state */
    private function inTemplateText(array $state): bool
    {
        return $state['templateStack'] !== []
            && $state['templateStack'][array_key_last($state['templateStack'])] === null;
    }

    /** @param LexicalState $state */
    private function continueTemplateText(string $char, string $next, array &$state, string &$code, int &$index): void
    {
        if ($state['templateEscaped']) {
            $state['templateEscaped'] = false;
        } elseif ($char === '\\') {
            $state['templateEscaped'] = true;
        } elseif ($char === '`') {
            $state['templateDelimiterSeen'] = true;
            array_pop($state['templateStack']);
        } elseif ($char === '$' && $next === '{') {
            $code .= ' ';
            $state['templateStack'][array_key_last($state['templateStack'])] = 0;
            $index++;
        }
    }

    /** @param LexicalState $state */
    private function continueRegex(string $char, array &$state): void
    {
        if ($state['escaped']) {
            $state['escaped'] = false;
        } elseif ($char === '\\') {
            $state['escaped'] = true;
        } elseif ($char === '[') {
            $state['regexClass'] = true;
        } elseif ($char === ']') {
            $state['regexClass'] = false;
        } elseif ($char === '/' && !$state['regexClass']) {
            $state['regex'] = false;
        }
    }

    /**
     * Start of a block comment, a template literal or a string literal.
     *
     * @param LexicalState $state
     */
    private function startLiteral(string $char, string $next, array &$state, string &$code, int &$index): bool
    {
        if ($char === '/' && $next === '*') {
            $code .= '  ';
            $state['blockComment'] = true;
            $index++;
        } elseif ($char === '`') {
            $code .= ' ';
            $state['templateDelimiterSeen'] = true;
            $state['templateStack'][] = null;
            $state['templateEscaped'] = false;
        } elseif ($char === "'" || $char === '"') {
            $code .= ' ';
            $state['quote'] = $char;
            $state['escaped'] = false;
        } else {
            return false;
        }

        return true;
    }

    /**
     * Inside a `${...}` expression: counts its braces; true for the `}` that closes it (blanked).
     *
     * @param LexicalState $state
     */
    private function closesTemplateExpression(string $char, array &$state, string &$code): bool
    {
        if ($state['templateStack'] === []) {
            return false;
        }
        $templateIndex = array_key_last($state['templateStack']);
        $templateDepth = $state['templateStack'][$templateIndex];
        if ($templateDepth === null) {
            return false;
        }

        if ($char === '}' && $templateDepth === 0) {
            $code .= ' ';
            $state['templateStack'][$templateIndex] = null;

            return true;
        }
        if ($char === '{') {
            $state['templateStack'][$templateIndex]++;
        } elseif ($char === '}') {
            $state['templateStack'][$templateIndex]--;
        }

        return false;
    }

    /**
     * A `/` that starts a JSX closing tag (kept) or a regex literal (blanked).
     *
     * @param LexicalState $state
     */
    private function scanSlash(string $next, array &$state, string &$code): bool
    {
        if ($this->isJsxClosingTagStart($code, $next)) {
            $code .= '/';

            return true;
        }

        if (!$this->startsRegexLiteral(
            trim(TypeScriptExpressionContext::lookbehind($state['previousCode'], $code, strlen($code))),
            $state['lastClosedBraceKind'],
        )) {
            return false;
        }

        $code .= ' ';
        $state['regex'] = true;
        $state['regexClass'] = false;
        $state['escaped'] = false;

        return true;
    }

    /**
     * A code character, kept: generic parameter lists, JSX tags, braces.
     *
     * @param LexicalState $state
     */
    private function scanCode(
        string $line,
        int $index,
        array &$state,
        string &$code,
        bool $assignmentStartsArrow,
        bool $inJsxText,
        bool $inJsxTagMarkup,
    ): void {
        $char = $line[$index];
        $startsGeneric = $char === '<' && !$inJsxText && $this->startsGeneric($state, $code, $assignmentStartsArrow);
        $openedJsxTag = $char === '<' && !$startsGeneric && !$inJsxText && !$inJsxTagMarkup
            && $this->opensJsxTag($line, $index, $state);

        $this->trackGenericDepth($char, $index, $startsGeneric && !$openedJsxTag, $state, $code);
        $this->trackBrace($char, $state, $code);
        if ($this->jsxSyntax && !$openedJsxTag) {
            $this->jsx->advance($state['jsxContexts'], $char, $inJsxText, $inJsxTagMarkup);
        }

        $code .= $char;
    }

    /** @param LexicalState $state */
    private function startsGeneric(array $state, string $code, bool $assignmentStartsArrow): bool
    {
        if ($state['genericDepth'] > 0) {
            return true;
        }

        return $this->startsGenericParameterList(
            rtrim(TypeScriptExpressionContext::lookbehind($state['previousCode'], $code, strlen($code))),
            end($state['braceScopes']) === 'declaration',
            $assignmentStartsArrow,
        );
    }

    /** @param LexicalState $state */
    private function opensJsxTag(string $line, int $index, array &$state): bool
    {
        if (!$this->jsxSyntax
            || !$this->jsx->startsTagAt($line, $index, $state['jsxCodeHistory'], $this->jsx->insideExpression($state['jsxContexts']))
        ) {
            return false;
        }

        $state['jsxContexts'][] = $this->jsx->newTagContext($line[$index + 1] ?? '');

        return true;
    }

    /** @param LexicalState $state */
    private function trackGenericDepth(string $char, int $index, bool $opensGeneric, array &$state, string $code): void
    {
        if ($opensGeneric) {
            $state['genericDepth']++;
            $state['genericOffsets'][] = $index;
        } elseif (
            $char === '>'
            && $state['genericDepth'] > 0
            && !str_ends_with(rtrim(substr($code, -TypeScriptExpressionContext::LOOKBEHIND_BYTES)), '=')
        ) {
            $state['genericDepth']--;
        } elseif ($char === ';' && $state['genericDepth'] > 0) {
            $state['genericDepth'] = 0;
        }
    }

    /** @param LexicalState $state */
    private function trackBrace(string $char, array &$state, string $code): void
    {
        if ($char === '{') {
            $braceContext = trim(TypeScriptExpressionContext::lookbehind($state['previousCode'], $code, strlen($code)));
            $braceKind = $state['genericDepth'] > 0 ? 'expression' : $this->openingBraceKind($braceContext);
            $state['braceKinds'][] = $braceKind;
            $state['braceScopes'][] = $this->openingBraceScope($braceContext);
            $braceIsBody = $state['genericDepth'] === 0
                && ($braceKind === 'block' || $this->isCallableBodyContext($braceContext));
            $state['lastOpenedBraceIsBody'] = $braceIsBody;
            $state['openedBodyCount'] += $braceIsBody ? 1 : 0;
            $state['lastClosedBraceKind'] = null;
        } elseif ($char === '}') {
            $state['lastClosedBraceKind'] = array_pop($state['braceKinds']) ?? 'block';
            array_pop($state['braceScopes']);
        } elseif (!ctype_space($char)) {
            $state['lastClosedBraceKind'] = null;
        }
    }

    /** @param LexicalState $state */
    private function endLine(array &$state, string $code): void
    {
        if (!$state['escaped']) {
            $state['quote'] = null;
        }
        $state['escaped'] = false;
        $state['regex'] = false;
        $state['regexClass'] = false;
        if (trim($code) !== '') {
            $state['previousCode'] = TypeScriptExpressionContext::appendHistory($state['previousCode'], $code);
            $state['jsxCodeHistory'] = TypeScriptExpressionContext::appendHistory($state['jsxCodeHistory'], $code);
        }
    }

    private function startsGenericParameterList(
        string $code,
        bool $inDeclarationBody,
        bool $assignmentStartsArrow,
    ): bool {
        if (preg_match('/\b(?:function|class|interface|type)\s+[A-Za-z_$][\w$]*\s*$/', $code) === 1) {
            return true;
        }

        if (
            preg_match(
                '/(?:^|[;{}])\s*'
                . '(?:(?:export|public|private|protected|readonly|static|abstract|override|declare|accessor)\s+)*'
                . '(?:(?:const|let|var)\s+)?[A-Za-z_$][\w$]*\s*=\s*(?:async\s*)?$/',
                $code,
            ) === 1
        ) {
            return $assignmentStartsArrow;
        }

        if (!$inDeclarationBody) {
            return false;
        }

        if (
            preg_match(
                '/(?:^|[;{}])\s*(?:(?:public|private|protected|readonly|static|abstract|override|async|get|set)\s+)*'
                . '([A-Za-z_$][\w$]*)\s*$/',
                $code,
                $match,
            ) !== 1
        ) {
            return false;
        }

        return !in_array($match[1], self::NON_METHOD_NAMES, true);
    }

    private function openingBraceScope(string $code): string
    {
        if (preg_match('/\b(?:class|interface)\b[^{};]*$/', $code) === 1) {
            return 'declaration';
        }

        return $this->isCallableBodyContext($code) ? 'callable' : 'other';
    }

    private function startsRegexLiteral(string $code, ?string $lastClosedBraceKind): bool
    {
        $trimmed = rtrim($code);
        if ($trimmed === '') {
            return true;
        }

        if (str_ends_with($trimmed, '}')) {
            return $lastClosedBraceKind === 'block';
        }

        if (str_ends_with($trimmed, '...')) {
            return true;
        }

        if (str_ends_with($trimmed, '++') || str_ends_with($trimmed, '--')) {
            return false;
        }

        if (preg_match('/(?:^|[=(:,!&|?{}\[\];+*%~^<>\/-]|=>)\s*$/', $trimmed) === 1) {
            return true;
        }

        if ($this->followsControlHeader($trimmed)) {
            return true;
        }

        return preg_match('/\b(?:return|throw|case|delete|void|typeof|instanceof|in|of|yield|await|else|do|new|debugger)\s*$/', $trimmed) === 1
            || preg_match('/\b(?:break|continue)(?:\s+[A-Za-z_$][\w$]*)?\s*$/', $trimmed) === 1;
    }

    private function openingBraceKind(string $code): string
    {
        $trimmed = rtrim($code);
        if ($trimmed === '') {
            return 'block';
        }

        if (str_ends_with($trimmed, '=>')) {
            return 'expression';
        }

        $constructKind = $this->functionOrClassBraceKind($trimmed);
        if ($constructKind !== null) {
            return $constructKind;
        }

        if (preg_match('/\b(?:interface|enum|namespace|module|try|finally|else|do)\s*$/', $trimmed) === 1) {
            return 'block';
        }

        if (preg_match('/\b(?:class|interface|enum|namespace|module)\s+[A-Za-z_$][\w$]*(?:\s*<[^{}]+>)?\s*$/', $trimmed) === 1) {
            return 'block';
        }

        if (
            preg_match('/(?:^|[=(:,\[!&|?;+*%~^<>\/-])\s*$/', $trimmed) === 1
            || preg_match('/\b(?:return|throw|case|yield|await|new|void|typeof|delete|default)\s*$/', $trimmed) === 1
        ) {
            return 'expression';
        }

        return 'block';
    }

    private function functionOrClassBraceKind(string $code): ?string
    {
        if (preg_match_all('/\b(?:function|class)\b/', $code, $matches, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $states = $this->delimiterStatesAt($code, [...array_column($matches[0], 1), strlen($code)]);
        $codeState = array_pop($states);
        for ($index = count($matches[0]) - 1; $index >= 0; $index--) {
            if ($states[$index] !== $codeState) {
                continue;
            }

            [$keyword, $offset] = $matches[0][$index];
            $header = substr($code, $offset + strlen($keyword));
            if (
                $this->containsTopLevelSemicolon($header)
                || $this->hasCompletedConstructBody($keyword, $header)
                || ($keyword === 'function' && preg_match('/:\s*$/', $header) === 1)
                || ($keyword === 'function' && !str_contains($header, '('))
            ) {
                continue;
            }

            $prefix = rtrim(substr($code, 0, $offset));
            if ($keyword === 'function') {
                $prefix = preg_replace('/\basync\s*$/', '', $prefix) ?? $prefix;
            }

            return TypeScriptExpressionContext::startsExpression(rtrim($prefix)) ? 'expression' : 'block';
        }

        return null;
    }

    private function isCallableBodyContext(string $code): bool
    {
        if (str_ends_with(rtrim($code), '=>')) {
            return true;
        }

        if ($this->functionOrClassBraceKind($code) !== null) {
            return true;
        }

        return preg_match(
            '/(?:^|[{};])\s*(?:(?:public|private|protected|readonly|static|abstract|override|async|get|set)\s+)*'
            . '[A-Za-z_$][\w$]*(?:\s*<[^;{}]*>)?\s*\([\s\S]*\)\s*(?::\s*[^=;{}][^=;]*)?$/',
            $code,
        ) === 1;
    }

    /**
     * Delimiter state of the text before each offset, computed in one pass over $code:
     * the parenthesis/bracket depth (never below zero) and the count of `{` minus `}`.
     * The text between two offsets has as many `{` as `}` when their balances match.
     *
     * @param list<int> $offsets ascending byte offsets
     * @return list<array{depth: array{parentheses: int, brackets: int}, braceBalance: int}>
     */
    private function delimiterStatesAt(string $code, array $offsets): array
    {
        $states = [];
        $parentheses = 0;
        $brackets = 0;
        $braceBalance = 0;
        $position = 0;
        foreach ($offsets as $offset) {
            while (($position += strcspn($code, '()[]{}', $position, $offset - $position)) < $offset) {
                $char = $code[$position++];
                if ($char === '(') {
                    $parentheses++;
                } elseif ($char === ')') {
                    $parentheses = max(0, $parentheses - 1);
                } elseif ($char === '[') {
                    $brackets++;
                } elseif ($char === ']') {
                    $brackets = max(0, $brackets - 1);
                } elseif ($char === '{') {
                    $braceBalance++;
                } else {
                    $braceBalance--;
                }
            }
            $states[] = [
                'depth' => ['parentheses' => $parentheses, 'brackets' => $brackets],
                'braceBalance' => $braceBalance,
            ];
        }

        return $states;
    }

    private function hasCompletedConstructBody(string $keyword, string $header): bool
    {
        $bracePairs = $this->topLevelBracePairs($header);
        if ($bracePairs === 0) {
            return false;
        }

        if ($keyword !== 'function' || $bracePairs > 1) {
            return true;
        }

        $lastParameter = strrpos($header, ')');
        return $lastParameter === false || !str_contains(substr($header, $lastParameter + 1), ':');
    }

    /** Closed `{...}` pairs of $header outside parentheses and brackets. */
    private function topLevelBracePairs(string $header): int
    {
        $parentheses = 0;
        $brackets = 0;
        $bracePairs = 0;
        $openTopLevelBrace = false;
        $length = strlen($header);
        $position = 0;
        while (($position += strcspn($header, '()[]{}', $position)) < $length) {
            $char = $header[$position++];
            if ($char === '(') {
                $parentheses++;
            } elseif ($char === ')') {
                $parentheses = max(0, $parentheses - 1);
            } elseif ($char === '[') {
                $brackets++;
            } elseif ($char === ']') {
                $brackets = max(0, $brackets - 1);
            } elseif ($char === '{' && $parentheses === 0 && $brackets === 0) {
                $openTopLevelBrace = true;
            } elseif ($char === '}' && $openTopLevelBrace && $parentheses === 0 && $brackets === 0) {
                $bracePairs++;
                $openTopLevelBrace = false;
            }
        }

        return $bracePairs;
    }

    private function containsTopLevelSemicolon(string $code): bool
    {
        $parentheses = 0;
        $brackets = 0;
        $braces = 0;
        $length = strlen($code);
        $position = 0;
        while (($position += strcspn($code, '()[]{};', $position)) < $length) {
            $char = $code[$position++];
            if ($char === '(') {
                $parentheses++;
            } elseif ($char === ')') {
                $parentheses = max(0, $parentheses - 1);
            } elseif ($char === '[') {
                $brackets++;
            } elseif ($char === ']') {
                $brackets = max(0, $brackets - 1);
            } elseif ($char === '{') {
                $braces++;
            } elseif ($char === '}') {
                $braces = max(0, $braces - 1);
            } elseif ($char === ';' && $parentheses === 0 && $brackets === 0 && $braces === 0) {
                return true;
            }
        }

        return false;
    }

    private function isJsxClosingTagStart(string $code, string $next): bool
    {
        return str_ends_with(rtrim(substr($code, -TypeScriptExpressionContext::LOOKBEHIND_BYTES)), '<')
            && preg_match('/[A-Za-z_$>]/', $next) === 1;
    }

    private function followsControlHeader(string $code): bool
    {
        if (!str_ends_with($code, ')')) {
            return false;
        }

        $depth = 0;
        for ($index = strlen($code) - 1; $index >= 0; $index--) {
            if ($code[$index] === ')') {
                $depth++;
                continue;
            }
            if ($code[$index] !== '(') {
                continue;
            }

            $depth--;
            if ($depth === 0) {
                $prefix = rtrim(substr($code, 0, $index));

                return preg_match('/\b(?:if|while|for(?:\s+await)?|with)$/', $prefix) === 1;
            }
        }

        return false;
    }
}
