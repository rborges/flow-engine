<?php

namespace FlowEngine\Infrastructure\Analyzer;

interface FileParser
{
    /**
     * Parsers that detect declarations by prefix may add `diagnostics`: lines that look like a
     * declaration but did not become a node (`['line' => int, 'text' => string]`).
     *
     * @param string $file Absolute file path
     * @return array{nodes: array, edges: array, diagnostics?: array<int, array{line: int, text: string}>}
     */
    public function parse(string $file): array;
}

