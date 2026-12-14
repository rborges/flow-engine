<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\AppMap\ApplicationMapBuilder;
use FlowEngine\Application\AppMap\GitRevisionReader;
use FlowEngine\Application\MCP\McpTool;
use FlowEngine\Application\ProjectMap\ProjectLookupBuilder;
use FlowEngine\Bootstrap\CatalogServiceBuilder;
use FlowEngine\Domain\Contracts\Flow as FlowContract;

/** `flow_lookup`: In-depth inspection of one target, a batch of targets or all targets of a type. */
final class FlowLookupTool implements McpToolUnit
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
            name: 'flow_lookup',
            description: <<<'DESC'
[STEP 2 - PRIMARY] Use after flow_map to inspect one or more targets in depth without dumping the whole project.

SINGLE TARGET (default, backward-compatible):
  Pass `target` (string) to look up exactly one item. Returns a focused ProjectLookupDTO.
  Not-found throws an error — use flow_find first if you are unsure of the exact identifier.

BATCH (multiple targets):
  Pass `targets` as a JSON array of FQN strings to inspect several items in one call.
  Examples (PHP):  "targets": ["App\\Http\\Controllers\\UserController::index", "App\\Services\\UserService::create"]
  Examples (TS):   "targets": ["typescript:user%2Eservice.UserService::getUser", "typescript:helpers::formatDate"]
  Examples (Python): "targets": ["python:App.src.sample::a", "python:App.src.sample.C::m"]
  - Results are returned in input order; duplicates are deduplicated before processing.
  - Not-found items are collected in `notFound[]` and do NOT abort the other results.
  - `limit` caps how many are processed (default 20, clamp 1–50). Excess goes to `droppedTargets[]`.
  - When batch size > 5, `format` is coerced to `summary` automatically (warning added).
  - `format=diagram` is PROHIBITED in batch mode (diagram is a single-target visual).

ALL TARGETS (enumerate every item of a type):
  Pass `targets: "all"` (string literal) to auto-expand all known items for the given targetType.
  Example: "targets": "all", "targetType": "boundary"
  - Supported targetTypes: area, entrypoint, boundary, service (catalog only).
  - REJECTED targetTypes: node ("too many nodes — use flow_find or targetType=entrypoint"),
    path ("path requires a single entrypoint — not batchable").
  - `limit` still applies (default 20).

MUTUAL EXCLUSION: Provide EITHER `target` OR `targets`, never both.
  Missing both → error: "Missing required parameter: target or targets"
  Both present  → error: "Provide either target or targets, not both"

RETURN SHAPE:
  - Single `target` → kind="lookup_result" (ProjectLookupDTO, same as before)
  - `targets` array or "all" → kind="lookup_batch_result" (ProjectBatchLookupDTO)
DESC . ' ' . $this->supportSummary,
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'project' => [
                        'type' => 'string',
                        'description' => 'Absolute path to one project root. Mutually exclusive with catalog.',
                    ],
                    'catalog' => [
                        'type' => 'string',
                        'description' => 'Path to a flow-services.json catalog for multi-service lookup. Mutually exclusive with project.',
                    ],
                    'targetType' => [
                        'type' => 'string',
                        'description' => 'Required. One of: area, entrypoint, node, service, boundary, path. '
                            . 'Note: targets="all" is NOT supported for node or path — use flow_find or targetType=entrypoint instead.',
                    ],
                    'target' => [
                        'type' => 'string',
                        'description' => 'Single target identifier (FQN, area name, boundary type, etc.) returned by flow_map. '
                            . 'Mutually exclusive with `targets`. Not-found throws an error. For targetType node or entrypoint (project scope):'
                            . McpTools::APPROXIMATE_TARGET_NOTE,
                    ],
                    'targets' => [
                        'oneOf' => [
                            [
                                'type'  => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            [
                                'type' => 'string',
                                'enum' => ['all'],
                            ],
                        ],
                        'description' => 'List of target identifiers OR the string literal "all". '
                            . 'Mutually exclusive with `target`. '
                            . 'Array: ["FQN1","FQN2",...] — batch lookup, not-found collected in notFound[]. '
                            . '"all": auto-expands all known identifiers for the given targetType (area/entrypoint/boundary/service). '
                            . 'limit applies in both cases. format=diagram is prohibited; format coerced to summary when >5 items.',
                    ],
                    'format' => [
                        'type' => 'string',
                        'description' => 'Output format: summary (default), context, or diagram. '
                            . 'In batch/all mode: diagram is prohibited; summary is auto-enforced when >5 targets.',
                    ],
                    'depth' => [
                        'type' => 'integer',
                        'description' => 'Structural traversal depth. Default: 1.',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Maximum number of items to process in batch or all mode. Default: 20, clamp [1, 50]. Ignored when using single `target`.',
                    ],
                ],
                'required' => ['targetType'],
            ],
            handler: $this->handle(...),
        );
    }

    /** @param array<string, mixed> $args */
    public function handle(array $args): string
    {
        $scope = $this->arguments->resolveScope($args);
        $depth = $this->arguments->normalizeDepth($args['depth'] ?? 1);
        $targetType = strtolower(trim((string) ($args['targetType'] ?? '')));

        [$isBatch, $resolvedTargets] = $this->normalizeLookupTargets($args);

        return $isBatch
            ? $this->batch($args, $scope, $targetType, $resolvedTargets, $depth)
            : $this->single($args, $scope, $targetType, $depth);
    }

    /**
     * Batch/all: validates the format restrictions up front, then looks up in the catalog or the project.
     *
     * @param array<string, mixed> $args
     * @param string[]|null $resolvedTargets null means "all" (expanded after the analysis)
     */
    private function batch(array $args, string $scope, string $targetType, ?array $resolvedTargets, int $depth): string
    {
        $limit = $this->normalizeLookupLimit($args['limit'] ?? 20);
        $warnings = [];

        $rawFormat = strtolower(trim((string) ($args['format'] ?? 'summary')));
        if ($rawFormat === 'diagram') {
            throw new \InvalidArgumentException(
                'format=diagram is only valid with a single target. '
                . 'In batch or all mode use format=summary or format=context.'
            );
        }

        $format = $this->normalizeLookupFormat($rawFormat !== '' ? $rawFormat : 'summary');

        // Early coerce for explicit lists (>5 before expand); "all" (null) is coerced after expand
        if ($resolvedTargets !== null && count($resolvedTargets) > 5 && $format !== 'summary') {
            $warnings[] = 'Batch size > 5: format coerced to summary.';
            $format = 'summary';
        }

        $builder = new ProjectLookupBuilder();

        if ($scope === 'catalog') {
            return $this->batchInCatalog($args, $builder, $targetType, $resolvedTargets, $format, $depth, $limit, $warnings);
        }

        return $this->batchInProject($args, $builder, $targetType, $resolvedTargets, $format, $depth, $limit, $warnings);
    }

    /**
     * @param array<string, mixed> $args
     * @param string[]|null $resolvedTargets
     * @param string[] $warnings
     */
    private function batchInCatalog(
        array $args,
        ProjectLookupBuilder $builder,
        string $targetType,
        ?array $resolvedTargets,
        string $format,
        int $depth,
        int $limit,
        array $warnings,
    ): string {
        $catalogPath = $this->arguments->normalizeCatalogPath((string) ($args['catalog'] ?? ''));
        $services = (new CatalogServiceBuilder())->buildServices($catalogPath, true);
        $appmap = (new ApplicationMapBuilder(revisions: GitRevisionReader::disabled()))->build($services);

        // Expand "all" for catalog
        if ($resolvedTargets === null) {
            $resolvedTargets = $builder->expandAllCatalogTargets($services, $targetType, $appmap);
        }

        // Coerce format=summary when >5 targets (may have grown after expand)
        if (count($resolvedTargets) > 5 && $format !== 'summary') {
            $warnings[] = 'Batch size > 5 after "all" expansion: format coerced to summary.';
            $format = 'summary';
        }

        $batchResult = $builder->lookupCatalogBatch(
            $catalogPath,
            $appmap,
            $services,
            $targetType,
            $resolvedTargets,
            $format,
            $depth,
            $limit
        );

        $payload = $batchResult->toArray();
        $payload['warnings'] = array_merge($warnings, $payload['warnings']);
        $payload = $this->output->attachCatalogMetadata($payload, $services);

        return $this->output->encodeJson(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * @param array<string, mixed> $args
     * @param string[]|null $resolvedTargets
     * @param string[] $warnings
     */
    private function batchInProject(
        array $args,
        ProjectLookupBuilder $builder,
        string $targetType,
        ?array $resolvedTargets,
        string $format,
        int $depth,
        int $limit,
        array $warnings,
    ): string {
        $projectPath = $this->arguments->normalizeProjectPath((string) ($args['project'] ?? ''));
        $this->arguments->assertProjectPathExists($projectPath);
        [$container, $stalenessReport] = $this->projects->prepare($projectPath);
        $builder = $builder->withAnalysisTimestamp($container->analysisTimestamp());
        $flow = $container->getFlow();

        // Expand "all" for project
        if ($resolvedTargets === null) {
            $resolvedTargets = $builder->expandAllTargets($flow, $targetType);
        }

        // Coerce format=summary when >5 targets (may have grown after expand)
        if (count($resolvedTargets) > 5 && $format !== 'summary') {
            $warnings[] = 'Batch size > 5: format coerced to summary.';
            $format = 'summary';
        }

        $batchResult = $builder->lookupProjectBatch(
            $projectPath,
            $flow,
            $targetType,
            $resolvedTargets,
            $format,
            $depth,
            $limit
        );

        $payload = $batchResult->toArray();
        $payload['warnings'] = array_merge($warnings, $payload['warnings']);
        $payload = $this->output->attachProjectWarnings($payload, $container, $stalenessReport);

        $payload = $this->output->attachProjectMetadata($payload, $container->configResolution());

        return $this->output->encodeJson(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Single target path (original behavior, backward-compatible).
     *
     * @param array<string, mixed> $args
     */
    private function single(array $args, string $scope, string $targetType, int $depth): string
    {
        $target = trim((string) ($args['target'] ?? ''));
        $format = $this->normalizeLookupFormat($args['format'] ?? 'summary');
        $builder = new ProjectLookupBuilder();

        if ($scope === 'catalog') {
            return $this->singleInCatalog($args, $builder, $targetType, $target, $format, $depth);
        }

        return $this->singleInProject($args, $builder, $targetType, $target, $format, $depth);
    }

    /** @param array<string, mixed> $args */
    private function singleInCatalog(
        array $args,
        ProjectLookupBuilder $builder,
        string $targetType,
        string $target,
        string $format,
        int $depth,
    ): string {
        $catalogPath = $this->arguments->normalizeCatalogPath((string) ($args['catalog'] ?? ''));
        $services = (new CatalogServiceBuilder())->buildServices($catalogPath, true);
        $appmap = (new ApplicationMapBuilder(revisions: GitRevisionReader::disabled()))->build($services);
        $result = $builder->lookupCatalog($catalogPath, $appmap, $services, $targetType, $target, $format, $depth);
        if (is_string($result)) {
            return $this->output->prefixCatalogFallbackNote($result, $services);
        }

        return $this->output->encodeJson(
            $this->output->attachCatalogMetadata($result->toArray(), $services),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /** @param array<string, mixed> $args */
    private function singleInProject(
        array $args,
        ProjectLookupBuilder $builder,
        string $targetType,
        string $target,
        string $format,
        int $depth,
    ): string {
        $projectPath = $this->arguments->normalizeProjectPath((string) ($args['project'] ?? ''));
        $this->arguments->assertProjectPathExists($projectPath);
        [$container, $stalenessReport] = $this->projects->prepare($projectPath);
        $builder = $builder->withAnalysisTimestamp($container->analysisTimestamp());

        $flow = $container->getFlow();
        $resolution = null;
        if (in_array($targetType, ['node', 'entrypoint'], true) && !$this->isClassId($flow, $target)) {
            $resolution = $this->output->resolveNodeTarget($flow, $target);
            $target = (string) $resolution->id;
        }

        $result = $builder->lookupProject($projectPath, $flow, $targetType, $target, $format, $depth);

        if (is_string($result)) {
            $resolvedTarget = $resolution?->resolvedTarget();
            if ($resolvedTarget !== null) {
                $result = "> Note: target `{$resolvedTarget['query']}` resolved to `{$resolvedTarget['id']}` "
                    . "({$resolvedTarget['match']} match).\n\n" . $result;
            }
            $diagram = $this->output->prefixDiagramFallbackNote($result, $container->configResolution());
            return $this->output->prefixProjectWarnings($diagram, $container, $stalenessReport);
        }

        $resultArray = $this->output->attachProjectWarnings(
            $resolution !== null ? $this->output->withResolvedTarget($result->toArray(), $resolution) : $result->toArray(),
            $container,
            $stalenessReport,
        );

        return $this->output->encodeJson(
            $this->output->attachProjectMetadata($resultArray, $container->configResolution()),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Resolve the `target` / `targets` input into a [isBatch, targets|null] tuple.
     *
     * Returns:
     *   [false, null]         — single `target` mode (original path, no batch)
     *   [true, string[]]      — batch mode with explicit list (may be empty after dedup)
     *   [true, null]          — all mode ("all" string literal; caller must expand)
     *
     * @param array<string, mixed> $args
     * @return array{bool, string[]|null}
     */
    private function normalizeLookupTargets(array $args): array
    {
        $hasSingular = array_key_exists('target', $args) && trim((string) ($args['target'] ?? '')) !== '';
        $hasTargets  = array_key_exists('targets', $args);

        if ($hasSingular && $hasTargets) {
            throw new \InvalidArgumentException(
                'Provide either target or targets, not both.'
            );
        }

        if (!$hasSingular && !$hasTargets) {
            throw new \InvalidArgumentException(
                'Missing required parameter: target or targets. '
                . 'Pass target="FQN" for a single lookup, targets=["FQN1","FQN2"] for batch, '
                . 'or targets="all" to enumerate all items of the given targetType.'
            );
        }

        if ($hasSingular) {
            return [false, null];
        }

        // targets is present
        $raw = $args['targets'];

        if (is_string($raw)) {
            if (trim($raw) === 'all') {
                return [true, null]; // null signals "expand all"
            }
            throw new \InvalidArgumentException(
                'targets as a string only accepts the literal "all". '
                . 'To look up a single item use `target` instead. '
                . 'To look up multiple items pass targets as a JSON array.'
            );
        }

        if (!is_array($raw)) {
            throw new \InvalidArgumentException(
                'targets must be a JSON array of FQN strings or the string literal "all".'
            );
        }

        $list = array_values(array_map('strval', $raw));

        return [true, $list];
    }

    private function normalizeLookupFormat(mixed $value): string
    {
        $format = strtolower(trim((string) $value));
        if ($format === '') {
            return 'summary';
        }
        if (!in_array($format, ['summary', 'context', 'diagram'], true)) {
            throw new \InvalidArgumentException('Invalid format. Use summary, context, or diagram.');
        }

        return $format;
    }

    /**
     * Clamp a user-supplied limit to [1, 50], defaulting to 20.
     */
    private function normalizeLookupLimit(mixed $value): int
    {
        $limit = (int) $value;
        if ($limit < 1) {
            return 20;
        }

        return min(50, $limit);
    }

    /** A class id (`App\Service`) keeps flow_lookup's own error, which lists the class's methods. */
    private function isClassId(FlowContract $flow, string $target): bool
    {
        if ($target === '' || str_contains($target, '::')) {
            return false;
        }
        foreach ($flow->nodes() as $node) {
            if ($node->class() === $target) {
                return true;
            }
        }

        return false;
    }
}
