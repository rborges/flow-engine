<?php

namespace FlowEngine\Infrastructure\Analyzer;

interface FileParser
{
    /**
     * Parsers that detect declarations by prefix may add `diagnostics`: lines that look like a
     * declaration but did not become a node (`['line' => int, 'text' => string]`).
     *
     * The PHP parser may add `events`: event registrations, listener handlers and dispatch sites of the
     * file, joined across files into `event_listener` edges (`EventListenerEdgeResolver`).
     *
     * @param string $file Absolute file path
     * @return array{nodes: array, edges: array, diagnostics?: array<int, array{line: int, text: string}>, events?: array<string, array<int, array<string, mixed>>>}
     */
    public function parse(string $file): array;
}

