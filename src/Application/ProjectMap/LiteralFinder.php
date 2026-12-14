<?php

declare(strict_types=1);

namespace FlowEngine\Application\ProjectMap;

use FlowEngine\Application\AppMap\CommentStripper;
use FlowEngine\Application\AppMap\NodeLocator;
use FlowEngine\Domain\Contracts\Flow as FlowContract;
use PhpParser\Error as PhpParserError;
use PhpParser\Node as PhpNode;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * flow_find type=literal: string literals outside comments that contain the term, read from the files
 * at query time (nothing is stored in the graph). PHP via AST; Python, TS/JS, Go and Dart via CommentScanner.
 */
final class LiteralFinder
{
    public const MIN_QUERY_LENGTH = 3;

    private const LITERAL_MAX_LENGTH = 120;

    private ?Parser $phpParser = null;

    private CommentStripper $stripper;

    private NodeLocator $locator;

    public function __construct()
    {
        $this->stripper = new CommentStripper();
        $this->locator = new NodeLocator();
    }

    /**
     * @param string[] $files
     * @return array<string, mixed>
     */
    public function find(FlowContract $flow, array $files, string $query, int $limit): array
    {
        $query = trim($query);
        if (mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            throw new \InvalidArgumentException(
                "Literal search term '{$query}' is too short: use at least " . self::MIN_QUERY_LENGTH . ' characters.'
            );
        }

        $limit = max(1, min(50, $limit));
        $files = array_values(array_unique($files));
        sort($files);

        $matches = [];
        $truncated = false;
        foreach ($files as $file) {
            foreach ($this->literalsIn($file, $query) as [$line, $literal]) {
                if (count($matches) === $limit) {
                    $truncated = true;
                    break 2;
                }
                $matches[] = [
                    'file'    => $file,
                    'line'    => $line,
                    'node'    => $this->locator->locate($flow, $file, $line),
                    'literal' => $this->shorten($literal),
                ];
            }
        }

        return [
            'kind'      => 'literal_find',
            'query'     => $query,
            'type'      => 'literal',
            'matches'   => $matches,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param string[] $files
     * @param string[] $queries
     * @return array<string, mixed>
     */
    public function findMany(FlowContract $flow, array $files, array $queries, int $limit): array
    {
        $queries = array_values(array_unique(array_map('trim', $queries)));
        $results = array_map(fn(string $query): array => $this->find($flow, $files, $query, $limit), $queries);

        return [
            'kind'           => 'literal_find_batch',
            'queries'        => $queries,
            'type'           => 'literal',
            'limit'          => max(1, min(50, $limit)),
            'totalRequested' => count($queries),
            'returned'       => count($results),
            'truncated'      => in_array(true, array_column($results, 'truncated'), true),
            'results'        => $results,
            'warnings'       => [],
        ];
    }

    /**
     * @return list<array{int, string}> [line, literal text], in file order
     */
    private function literalsIn(string $file, string $query): array
    {
        $content = @file_get_contents($file);
        if (!is_string($content) || stripos($content, $query) === false) {
            return [];
        }

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        return $extension === 'php'
            ? $this->phpLiterals($content, $query)
            : $this->scannedLiterals($content, $extension, $query);
    }

    /**
     * @return list<array{int, string}>
     */
    private function phpLiterals(string $content, string $query): array
    {
        try {
            $ast = $this->phpParser()->parse($content) ?? [];
        } catch (PhpParserError) {
            return [];
        }

        $found = [];
        $nodes = (new NodeFinder())->find(
            $ast,
            static fn(PhpNode $node): bool => $node instanceof String_ || $node instanceof InterpolatedStringPart
        );
        foreach ($nodes as $node) {
            /** @var String_|InterpolatedStringPart $node */
            if (stripos($node->value, $query) === false) {
                continue;
            }

            // Line of the term inside a multi-line literal, from the raw source; escapes fall back to the start.
            $line = $node->getStartLine();
            $raw = substr($content, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
            $offset = stripos($raw, $query);
            if ($offset !== false) {
                $line += substr_count($raw, "\n", 0, $offset);
            }
            $found[] = [$line, $node->value];
        }

        usort($found, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return $found;
    }

    /**
     * @return list<array{int, string}>
     */
    private function scannedLiterals(string $content, string $extension, string $query): array
    {
        $found = [];
        foreach ($this->stripper->stringSegments($content, $extension) ?? [] as [$start, $end]) {
            $text = substr($content, $start, $end - $start);
            $offset = stripos($text, $query);
            if ($offset === false) {
                continue;
            }
            $found[] = [1 + substr_count($content, "\n", 0, $start + $offset), $text];
        }

        return $found;
    }

    /** Scrubbed first: a literal from a non-UTF-8 source must not make the whole payload unencodable. */
    private function shorten(string $literal): string
    {
        $literal = mb_scrub($literal, 'UTF-8');

        return mb_strlen($literal, 'UTF-8') > self::LITERAL_MAX_LENGTH
            ? mb_substr($literal, 0, self::LITERAL_MAX_LENGTH - 3, 'UTF-8') . '...'
            : $literal;
    }

    private function phpParser(): Parser
    {
        return $this->phpParser ??= (new ParserFactory())->createForNewestSupportedVersion();
    }
}
