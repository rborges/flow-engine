<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\MCP\McpTool;
use FlowEngine\Application\ProjectMap\LiteralFinder;
use FlowEngine\Application\ProjectMap\ProjectFindBuilder;

/** `flow_find`: Substring search over nodes, symbols and, opt-in, string literals. */
final class FlowFindTool implements McpToolUnit
{
    public function __construct(
        private McpToolArguments $arguments,
        private McpProjectLoader $projects,
        private McpToolOutput $output,
        private string $supportSummary,
    ) {}

    public function definition(): McpTool
    {
        return new McpTool(
            name: 'flow_find',
            description: '[STEP 2 - PRIMARY ALT] Use after flow_map when you know an approximate class or method name but not the exact ID. Pass query for one term or queries for several terms in one analyzed project. Returns matching nodes by substring, grouped by class. Also searches imports and top-level identifiers (type=symbol) — ideal for locating framework icons, utility functions, or grep-style searches (e.g. TriangleAlertIcon, lastError). Complements flow_lookup (which requires an exact ID): use flow_find first to discover the ID, then flow_lookup for depth. Opt-in type=literal searches string literals (rule ids, keys, event names) outside comments and returns file:line with the containing node. ' . $this->supportSummary,
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Absolute path to one project root.'],
                    'query'   => ['type' => 'string', 'description' => 'Single non-empty case-insensitive substring to search for in class and method names. Mutually exclusive with queries.'],
                    'queries' => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'description' => 'Batch of case-insensitive substrings to search in one analyzed project. Mutually exclusive with query.',
                    ],
                    'type'    => ['type' => 'string', 'description' => 'Optional filter: class, method, namespace, symbol, or literal. Default: all (literal is never included). Use symbol to search imports and top-level identifiers (functions, consts). Use literal to search string literals outside comments (term of at least 3 characters; PHP, Python, TypeScript/JavaScript, Go, Dart).'],
                    'limit'   => ['type' => 'integer', 'description' => 'Max results to return (default 10, max 50).'],
                ],
                'required' => ['project'],
            ],
            handler: $this->handle(...),
        );
    }

    /** @param array<string, mixed> $args */
    public function handle(array $args): string
    {
        $projectPath = $this->arguments->normalizeProjectPath((string) ($args['project'] ?? ''));
        $this->arguments->assertProjectPathExists($projectPath);
        [$isBatch, $queries] = $this->normalizeFindQueries($args);
        $type = isset($args['type']) ? strtolower(trim((string) $args['type'])) : null;
        $limit = min(50, max(1, (int) ($args['limit'] ?? 10)));

        if ($type !== null && !in_array($type, ['class', 'method', 'namespace', 'symbol', 'literal'], true)) {
            throw new \InvalidArgumentException(
                "Invalid type '{$type}': must be one of class, method, namespace, symbol, literal."
            );
        }

        [$container, $stalenessReport] = $this->projects->prepare($projectPath);

        if ($type === 'literal') {
            $literalFinder = new LiteralFinder();
            $files = $container->projectFiles();
            $result = $isBatch
                ? $literalFinder->findMany($container->getFlow(), $files, $queries, $limit)
                : $literalFinder->find($container->getFlow(), $files, $queries[0], $limit);
        } else {
            $builder = new ProjectFindBuilder();
            $result = $isBatch
                ? $builder->findManyInProject($projectPath, $container->getFlow(), $queries, $type ?: null, $limit)
                : $builder->findInProject($projectPath, $container->getFlow(), $queries[0], $type ?: null, $limit);
        }

        $result = $this->output->attachProjectWarnings($result, $container, $stalenessReport);

        return $this->output->encodeJson($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Resolve the `query` / `queries` input into a [isBatch, queries] tuple.
     *
     * @param array<string, mixed> $args
     * @return array{bool, string[]}
     */
    private function normalizeFindQueries(array $args): array
    {
        $hasQuery = array_key_exists('query', $args);
        $hasQueries = array_key_exists('queries', $args);

        if ($hasQuery && $hasQueries) {
            throw new \InvalidArgumentException(
                'Provide either query or queries, not both.'
            );
        }

        if (!$hasQuery && !$hasQueries) {
            throw new \InvalidArgumentException(
                'Missing required parameter: query or queries. '
                . 'Pass query="Name" for a single search or queries=["Name1","Name2"] for batch search.'
            );
        }

        if ($hasQuery) {
            $query = trim((string) ($args['query'] ?? ''));
            if ($query === '') {
                throw new \InvalidArgumentException('query must not be empty.');
            }

            return [false, [$query]];
        }

        $raw = $args['queries'];
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('queries must be a JSON array of non-empty strings.');
        }

        if ($raw === []) {
            throw new \InvalidArgumentException('queries must contain at least one search term.');
        }

        $queries = [];
        foreach ($raw as $query) {
            if (!is_string($query)) {
                throw new \InvalidArgumentException('queries must be a JSON array of non-empty strings.');
            }

            $query = trim($query);
            if ($query === '') {
                throw new \InvalidArgumentException('queries must not contain empty search terms.');
            }

            if (!in_array($query, $queries, true)) {
                $queries[] = $query;
            }
        }

        return [true, $queries];
    }
}
