<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\NodeIdCodec;

/**
 * `namespace`/`module`/`declare global` blocks open at the current line of one pass over a file,
 * and the brace depths where a declaration is modeled (module level and namespace bodies).
 * Names declared inside a namespace are qualified by it: module `m.~namespace~.A.B`, symbol key `A.B::name`.
 */
final class TypeScriptNamespaceScope
{
    private const PATTERN = '/^(?:(?:(?:export|declare)\s+)*(?:namespace|module)\s+(?<name>[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*|["\'][^"\']+["\'])|declare\s+(?<global>global))\s*(?<open>\{)?\s*(?<trivia>(?:\/\/.*|\/\*.*)?)$/';

    /** @var array<int, array{name: string, depth: int}> */
    private array $stack = [];

    /** @var string[]|null names of a header whose `{` has not been seen yet */
    private ?array $pendingNames = null;

    private bool $pendingBlockComment = false;

    /** @var string[]|null names whose `{` the current line opened */
    private ?array $openedNames = null;

    /** @var int[] */
    private array $declarationDepths = [0];

    /**
     * The line to lex, or null when it holds only the comments between a namespace header and its `{`
     * (skipped). The line that opens a pending header becomes `{`; a trailing comment after the `{` of
     * a header line is removed.
     */
    public function prepareLine(string $line): ?string
    {
        $this->openedNames = null;
        $trim = trim($line);

        if ($this->pendingNames === null && $this->pendingBlockComment) {
            $line = $this->stripTrivia($trim);
            if ($line === null) {
                return null;
            }
            $trim = trim($line);
        }

        if ($this->pendingNames !== null) {
            $token = $this->stripTrivia($trim);
            if ($token === null) {
                return null;
            }
            if ($this->isBlockOpenToken($token)) {
                $this->openedNames = $this->pendingNames;
                $this->pendingNames = null;

                return '{';
            }
            $this->pendingNames = null;
            $this->pendingBlockComment = false;
        }

        return $this->withoutHeaderTrivia($line, $trim);
    }

    /**
     * After the braces of the line: drops the namespaces it closed. True when the line opened a pending
     * header's block (there is nothing else to read on it).
     */
    public function afterDepth(int $depth): bool
    {
        $this->declarationDepths = array_values(array_filter(
            $this->declarationDepths,
            static fn(int $allowedDepth): bool => $allowedDepth <= $depth
        ));
        while ($this->stack !== [] && $depth < $this->stack[array_key_last($this->stack)]['depth']) {
            array_pop($this->stack);
        }

        if ($this->openedNames === null) {
            return false;
        }
        $this->open($this->openedNames, $depth);

        return true;
    }

    /**
     * True when the line is a namespace header (nothing else to read on it). A header where no
     * declaration is modeled (inside a function body) opens no scope.
     */
    public function declares(string $trim, int $depthBefore, int $depth): bool
    {
        if (!preg_match(self::PATTERN, $trim, $match)) {
            return false;
        }
        if (!$this->allowsDeclarationAt($depthBefore)) {
            return true;
        }

        $names = ($match['global'] ?? '') === 'global' ? [] : $this->names($match['name']);
        if (($match['open'] ?? '') === '{') {
            $this->open($names, $depth);
        } else {
            $this->pendingNames = $names;
        }

        return true;
    }

    /** A declaration starting at this brace depth is modeled (module level or a namespace body). */
    public function allowsDeclarationAt(int $depthBefore): bool
    {
        return in_array($depthBefore, $this->declarationDepths, true);
    }

    public function module(string $module): string
    {
        if ($this->stack === []) {
            return $module;
        }

        $encodedNamespace = implode('.', array_map(
            NodeIdCodec::encodeTypeScriptSegment(...),
            array_column($this->stack, 'name'),
        ));

        return $module . '.~namespace~.' . $encodedNamespace;
    }

    public function symbolKey(string $symbol): string
    {
        return self::keyOf($this->stack, $symbol);
    }

    /**
     * Resolve a local call from the innermost namespace through each lexical ancestor.
     *
     * @param array<string, string> $topLevel symbol key => node id
     */
    public function resolve(array $topLevel, string $symbol): ?string
    {
        for ($depth = count($this->stack); $depth >= 0; $depth--) {
            $key = self::keyOf(array_slice($this->stack, 0, $depth), $symbol);
            if (isset($topLevel[$key])) {
                return $topLevel[$key];
            }
        }

        return null;
    }

    /** @param array<int, array{name: string, depth: int}> $stack */
    private static function keyOf(array $stack, string $symbol): string
    {
        $namespace = implode('.', array_column($stack, 'name'));

        return $namespace === '' ? $symbol : $namespace . '::' . $symbol;
    }

    /** @param string[] $names */
    private function open(array $names, int $depth): void
    {
        $this->declarationDepths[] = $depth;
        foreach ($names as $name) {
            $this->stack[] = ['name' => $name, 'depth' => $depth];
        }
    }

    /** @return string[] */
    private function names(string $declarationName): array
    {
        if (
            (str_starts_with($declarationName, '"') && str_ends_with($declarationName, '"'))
            || (str_starts_with($declarationName, "'") && str_ends_with($declarationName, "'"))
        ) {
            return [substr($declarationName, 1, -1)];
        }

        return explode('.', $declarationName);
    }

    private function withoutHeaderTrivia(string $line, string $trim): string
    {
        if (!preg_match(self::PATTERN, $trim, $match)
            || ($match['open'] ?? '') !== '{'
            || ($match['trivia'] ?? '') === ''
        ) {
            return $line;
        }

        $comment = $match['trivia'];
        $suffix = $this->stripTrivia($comment);

        return substr($line, 0, (int) strpos($line, $comment)) . ($suffix ?? '');
    }

    /** The line without leading comments, or null when nothing else is left (tracks an open block comment). */
    private function stripTrivia(string $line): ?string
    {
        $remaining = trim($line);
        while (true) {
            if ($this->pendingBlockComment) {
                $end = strpos($remaining, '*/');
                if ($end === false) {
                    return null;
                }
                $this->pendingBlockComment = false;
                $remaining = trim(substr($remaining, $end + 2));
                continue;
            }

            if ($remaining === '' || str_starts_with($remaining, '//')) {
                return null;
            }
            if (!str_starts_with($remaining, '/*')) {
                return $remaining;
            }

            $end = strpos($remaining, '*/', 2);
            if ($end === false) {
                $this->pendingBlockComment = true;
                return null;
            }
            $remaining = trim(substr($remaining, $end + 2));
        }
    }

    private function isBlockOpenToken(string $token): bool
    {
        if (!str_starts_with($token, '{')) {
            return false;
        }

        $trailingTrivia = trim(substr($token, 1));
        if ($trailingTrivia === '') {
            return true;
        }

        return $this->stripTrivia($trailingTrivia) === null;
    }
}
