<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\AppMap\ApplicationMapBuilder;
use FlowEngine\Application\AppMap\GitRevisionReader;
use FlowEngine\Application\MCP\McpTool;
use FlowEngine\Application\ProjectMap\ProjectMapBuilder;
use FlowEngine\Bootstrap\CatalogServiceBuilder;
use FlowEngine\Bootstrap\Container;
use FlowEngine\Bootstrap\LanguageSupportCatalog;

/** `flow_map`: Structural map of one project or a flow-services catalog. */
final class FlowMapTool implements McpToolUnit
{
    public function __construct(
        private McpToolArguments $arguments,
        private McpProjectLoader $projects,
        private McpToolOutput $output,
        private LanguageSupportCatalog $languageSupportCatalog,
        private string $supportSummary,
    ) {}

    public function definition(): McpTool
    {
        return new McpTool(
            name: 'flow_map',
            description: '[STEP 1 - PRIMARY] Use first, before opening code files, to understand the project or catalog. It returns a deterministic structural map that saves tokens, avoids blind exploration, and points to the next precise lookup target. After this, drill down with flow_lookup (exact ID) or flow_find (substring search). ' . $this->supportSummary,
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'project' => ['type' => 'string', 'description' => 'Absolute path to one project root.'],
                    'catalog' => ['type' => 'string', 'description' => 'Path to a flow-services.json catalog for multi-service mapping.'],
                    'scope' => ['type' => 'string', 'description' => 'Optional scope: auto, single, or catalog.'],
                    'mode' => ['type' => 'string', 'description' => 'Optional mode: summary or full. Default: summary.'],
                    'depth' => ['type' => 'integer', 'description' => 'Optional structural depth. Default: 1.'],
                ],
            ],
            handler: $this->handle(...),
        );
    }

    /** @param array<string, mixed> $args */
    public function handle(array $args): string
    {
        $extraWarnings = $this->extractDeprecatedWarnings($args);
        $scope = $this->arguments->resolveScope($args);
        $mode = $this->arguments->normalizeMode($args['mode'] ?? 'summary');
        $depth = $this->arguments->normalizeDepth($args['depth'] ?? 1);
        $builder = new ProjectMapBuilder();

        $jsonFlags = $mode === 'summary'
            ? JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            : JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        if ($scope === 'catalog') {
            $catalogPath = $this->arguments->normalizeCatalogPath((string) ($args['catalog'] ?? ''));
            $services = (new CatalogServiceBuilder())->buildServices($catalogPath, true);
            $appmap = (new ApplicationMapBuilder(revisions: GitRevisionReader::disabled()))->build($services);
            $capabilities = $this->catalogCapabilities($services);
            $payload = $builder->buildForCatalog($catalogPath, $appmap, $services, $capabilities, $mode, $depth, $extraWarnings)->toArray();

            return $this->output->encodeJson(
                $this->output->attachCatalogMetadata($payload, $services),
                $jsonFlags
            );
        }

        $projectPath = $this->arguments->normalizeProjectPath((string) ($args['project'] ?? ''));
        $this->arguments->assertProjectPathExists($projectPath);
        [$container, $stalenessReport] = $this->projects->prepare($projectPath);
        $capabilities = $this->singleProjectCapabilities($container);

        $payload = $builder->buildForProject($projectPath, $container->getFlow(), $capabilities, $mode, $depth, $extraWarnings, $container->analysisTimestamp())->toArray();
        $payload = $this->output->attachProjectWarnings($payload, $container, $stalenessReport);
        $payload['parseDiagnostics'] = $container->parseDiagnostics();

        return $this->output->encodeJson(
            $this->output->attachProjectMetadata($payload, $container->configResolution()),
            $jsonFlags
        );
    }

    /**
     * Collect warnings for removed/deprecated input parameters (e.g. include_hotspots).
     *
     * @param array<string, mixed> $args
     * @return string[]
     */
    private function extractDeprecatedWarnings(array $args): array
    {
        $warnings = [];

        if (array_key_exists('include_hotspots', $args)) {
            $warnings[] = 'include_hotspots is no longer supported; use mode=summary|full';
        }

        return $warnings;
    }

    /**
     * @return array<string, mixed>
     */
    private function singleProjectCapabilities(Container $container): array
    {
        $configuredScanLanguages = $this->languageSupportCatalog->supportedConfiguredLanguages($container->configuredScanExtensions());
        $detectedProjectLanguages = $this->languageSupportCatalog->detectFromFiles($container->projectFiles());

        return [
            'supportedLanguages' => $this->languageSupportCatalog->supportedLanguagesPayload(),
            'configuredScanLanguages' => $configuredScanLanguages,
            'detectedProjectLanguages' => $detectedProjectLanguages,
            'summary' => $this->languageSupportCatalog->payloadSummary(),
        ];
    }

    /**
     * @param array<int, \FlowEngine\Application\AppMap\ServiceInfo> $services
     * @return array<string, mixed>
     */
    private function catalogCapabilities(array $services): array
    {
        $configured = [];
        $detected = [];

        foreach ($services as $service) {
            foreach ($service->configuredScanLanguages as $languageId) {
                $configured[$languageId] = true;
            }
            foreach ($service->languages() as $languageId) {
                $detected[$languageId] = true;
            }
        }

        $configuredLanguages = $this->languageSupportCatalog->sortLanguageIds(array_keys($configured));
        $detectedProjectLanguages = $this->languageSupportCatalog->sortLanguageIds(array_keys($detected));

        return [
            'supportedLanguages' => $this->languageSupportCatalog->supportedLanguagesPayload(),
            'configuredScanLanguages' => $configuredLanguages,
            'detectedProjectLanguages' => $detectedProjectLanguages,
            'summary' => $this->languageSupportCatalog->payloadSummary(),
        ];
    }
}
