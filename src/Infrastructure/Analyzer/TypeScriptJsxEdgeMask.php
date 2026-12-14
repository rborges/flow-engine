<?php

namespace FlowEngine\Infrastructure\Analyzer;

/**
 * Edge mask of the structural code of a .jsx/.tsx file, line by line: JSX markup and element text
 * blanked (`<p>save(draft)</p>` is not a call), `{...}` expressions kept, offsets unchanged.
 * Without JSX syntax every line is returned as is.
 *
 * @phpstan-import-type JsxContext from TypeScriptJsxTracker
 */
final class TypeScriptJsxEdgeMask
{
    private readonly TypeScriptJsxTracker $jsx;

    /** @var array<int, JsxContext> */
    private array $contexts = [['type' => 'code']];

    private string $codeHistory = '';

    public function __construct(private readonly bool $jsxSyntax)
    {
        $this->jsx = new TypeScriptJsxTracker();
    }

    /**
     * @param int[] $genericOffsets offsets of the `<` that the scanner read as generic parameter lists
     */
    public function mask(string $structuralMask, array $genericOffsets = []): string
    {
        $edgeMask = $structuralMask;
        if ($this->jsxSyntax) {
            for ($index = 0, $length = strlen($structuralMask); $index < $length; $index++) {
                $this->maskCharacter($structuralMask, $index, $edgeMask, $genericOffsets);
            }
        }

        if (trim($structuralMask) !== '') {
            $this->codeHistory = TypeScriptExpressionContext::appendHistory($this->codeHistory, $structuralMask);
        }

        return $edgeMask;
    }

    /** @param int[] $genericOffsets */
    private function maskCharacter(string $code, int $index, string &$edgeMask, array $genericOffsets): void
    {
        $context = $this->contexts[array_key_last($this->contexts)];
        if ($context['type'] === 'code') {
            $this->openTagAt($code, $index, $edgeMask, $genericOffsets, false);
        } elseif ($context['type'] === 'children') {
            $this->maskInChildren($code, $index, $edgeMask, $genericOffsets);
        } elseif (($context['braceDepth'] ?? 0) > 0) {
            $this->maskInTagExpression($code, $index, $edgeMask, $genericOffsets);
        } else {
            $this->maskInTagMarkup($code[$index], $edgeMask, $index);
        }
    }

    /**
     * A `<` that opens a JSX tag: blanked and pushed.
     *
     * @param int[] $genericOffsets
     */
    private function openTagAt(string $code, int $index, string &$edgeMask, array $genericOffsets, bool $insideJsxExpression): bool
    {
        if ($code[$index] !== '<'
            || in_array($index, $genericOffsets, true)
            || !$this->jsx->startsTagAt($code, $index, $this->codeHistory, $insideJsxExpression)
        ) {
            return false;
        }

        $edgeMask[$index] = ' ';
        $this->contexts[] = $this->jsx->newTagContext($code[$index + 1] ?? '');

        return true;
    }

    /** @param int[] $genericOffsets */
    private function maskInChildren(string $code, int $index, string &$edgeMask, array $genericOffsets): void
    {
        $contextIndex = array_key_last($this->contexts);
        $expressionDepth = $this->contexts[$contextIndex]['expressionDepth'] ?? 0;
        $char = $code[$index];
        if ($expressionDepth === 0) {
            $this->maskText($char, $code[$index + 1] ?? '', $edgeMask, $index);

            return;
        }

        if ($this->openTagAt($code, $index, $edgeMask, $genericOffsets, true)) {
            return;
        }
        if ($char === '{') {
            $this->contexts[$contextIndex]['expressionDepth'] = $expressionDepth + 1;
        } elseif ($char === '}') {
            $this->contexts[$contextIndex]['expressionDepth'] = max(0, $expressionDepth - 1);
        }
    }

    /** Element text: blanked; `<` opens a tag, `{` an expression. */
    private function maskText(string $char, string $next, string &$edgeMask, int $index): void
    {
        if ($char === '<') {
            $edgeMask[$index] = ' ';
            $this->contexts[] = $this->jsx->newTagContext($next);
        } elseif ($char === '{') {
            $this->contexts[array_key_last($this->contexts)]['expressionDepth'] = 1;
        } else {
            $edgeMask[$index] = ' ';
        }
    }

    /** @param int[] $genericOffsets */
    private function maskInTagExpression(string $code, int $index, string &$edgeMask, array $genericOffsets): void
    {
        if (!$this->openTagAt($code, $index, $edgeMask, $genericOffsets, true)) {
            $this->jsx->countExpressionBrace($this->contexts, (int) array_key_last($this->contexts), 'braceDepth', $code[$index]);
        }
    }

    private function maskInTagMarkup(string $char, string &$edgeMask, int $index): void
    {
        $contextIndex = array_key_last($this->contexts);
        $edgeMask[$index] = ' ';
        if ($char === '{') {
            $edgeMask[$index] = '{';
            $this->contexts[$contextIndex]['braceDepth'] = 1;
        } elseif ($char === '<') {
            $this->contexts[$contextIndex]['typeArgumentDepth']++;
        } elseif ($char === '>') {
            $this->jsx->closeTagOrTypeArgument($this->contexts);
        } elseif (!ctype_space($char)) {
            $this->contexts[$contextIndex]['lastNonSpace'] = $char;
        }
    }
}
