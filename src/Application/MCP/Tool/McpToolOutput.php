<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Application\DTO\StalenessReport;
use FlowEngine\Application\ProjectMap\NodeTargetResolution;
use FlowEngine\Application\ProjectMap\NodeTargetResolver;
use FlowEngine\Bootstrap\ConfigResolution;
use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Contracts\Flow as FlowContract;

/** Warnings, metadata and encoding shared by the MCP tool payloads. */
final class McpToolOutput
{
    /** @param array<string, mixed> $payload */
    public function attachProjectWarnings(
        array $payload,
        Container $container,
        StalenessReport $stalenessReport,
    ): array {
        $warnings = array_merge(
            is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [],
            $container->analysisWarnings(),
        );

        if ($stalenessReport->stale) {
            $payload['staleness'] = $stalenessReport->toArray();
            $warnings[] = $stalenessReport->summaryWarning();
        }

        $payload['warnings'] = array_values(array_unique(array_filter($warnings, 'is_string')));
        return $payload;
    }

    public function prefixProjectWarnings(
        string $markdown,
        Container $container,
        StalenessReport $stalenessReport,
    ): string {
        $warnings = $container->analysisWarnings();
        if ($stalenessReport->stale) {
            $warnings[] = $stalenessReport->summaryWarning();
        }
        $warnings = array_values(array_unique($warnings));
        if ($warnings === []) {
            return $markdown;
        }

        $prefix = implode("\n", array_map(
            static fn(string $warning): string => '> **Warning:** ' . $warning,
            $warnings,
        ));

        return $prefix . "\n\n" . $markdown;
    }

    /**
     * Exact id as is; otherwise the flow_find ranking picks the node. Ambiguous or unknown targets
     * fail with a JSON body listing `ambiguous` ids or `didYouMean` suggestions.
     */
    public function resolveNodeTarget(FlowContract $flow, string $target): NodeTargetResolution
    {
        $resolution = (new NodeTargetResolver())->resolve($flow, $target);
        if (!$resolution->isResolved()) {
            throw new \InvalidArgumentException($this->encodeJson(
                $resolution->unresolvedPayload(),
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ));
        }

        return $resolution;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function withResolvedTarget(array $payload, NodeTargetResolution $resolution): array
    {
        $resolvedTarget = $resolution->resolvedTarget();

        return $resolvedTarget === null ? $payload : $payload + ['resolvedTarget' => $resolvedTarget];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function attachProjectMetadata(array $payload, ConfigResolution $configResolution): array
    {
        $payload['metadata'] = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $payload['metadata']['configResolution'] = $configResolution->toArray();

        if ($configResolution->mode !== 'inferred_read_only') {
            return $payload;
        }

        $payload['warnings'] = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];
        $payload['warnings'][] = $this->projectInferenceWarning($configResolution);
        foreach ($configResolution->warnings as $warning) {
            $payload['warnings'][] = $warning;
        }
        $payload['warnings'] = array_values(array_unique($payload['warnings']));

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, \FlowEngine\Application\AppMap\ServiceInfo> $services
     * @return array<string, mixed>
     */
    public function attachCatalogMetadata(array $payload, array $services): array
    {
        $payload['metadata'] = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $payload['metadata']['configResolution'] = $this->catalogConfigResolution($services);

        $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];
        $staleServices = [];
        foreach ($services as $service) {
            foreach ($service->analysisWarnings as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $warnings[] = sprintf('%s: %s', $service->name, $warning);
                }
            }
            if ($service->staleness !== null) {
                $staleServices[$service->name] = $service->staleness;
            }
        }
        if ($staleServices !== []) {
            $payload['metadata']['staleness'] = $staleServices;
        }

        $inferred = array_values(array_filter(
            $services,
            static fn($service): bool => (($service->configResolution['mode'] ?? 'explicit_config') === 'inferred_read_only')
        ));

        if ($inferred !== []) {
            $warnings[] = sprintf(
                'Catalog includes services analyzed without flow-engine.json: %s.',
                implode(', ', array_map(static fn($service): string => $service->name, $inferred))
            );

            foreach ($inferred as $service) {
                foreach (($service->configResolution['warnings'] ?? []) as $warning) {
                    if (is_string($warning) && $warning !== '') {
                        $warnings[] = sprintf('%s: %s', $service->name, $warning);
                    }
                }
            }
        }

        if ($warnings !== []) {
            $payload['warnings'] = array_values(array_unique($warnings));
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function attachMetadataOnly(array $payload, ConfigResolution $configResolution): array
    {
        $payload['metadata'] = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $payload['metadata']['configResolution'] = $configResolution->toArray();

        return $payload;
    }

    public function prefixContextFallbackNote(string $markdown, ConfigResolution $configResolution): string
    {
        if ($configResolution->mode !== 'inferred_read_only') {
            return $markdown;
        }

        return '> Note: ' . $this->projectInferenceWarning($configResolution) . "\n\n" . $markdown;
    }

    public function prefixDiagramFallbackNote(string $markdown, ConfigResolution $configResolution): string
    {
        if ($configResolution->mode !== 'inferred_read_only') {
            return $markdown;
        }

        return "Note: " . $this->projectInferenceWarning($configResolution) . "\n\n" . $markdown;
    }

    /**
     * @param array<int, \FlowEngine\Application\AppMap\ServiceInfo> $services
     */
    public function prefixCatalogFallbackNote(string $markdown, array $services): string
    {
        $warnings = [];
        foreach ($services as $service) {
            foreach ($service->analysisWarnings as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $warnings[] = sprintf('%s: %s', $service->name, $warning);
                }
            }
        }

        $inferred = array_values(array_filter(
            $services,
            static fn($service): bool => (($service->configResolution['mode'] ?? 'explicit_config') === 'inferred_read_only')
        ));

        if ($inferred !== []) {
            $warnings[] = sprintf(
                'Catalog includes services analyzed without flow-engine.json: %s.',
                implode(', ', array_map(static fn($service): string => $service->name, $inferred))
            );
        }

        if ($warnings === []) {
            return $markdown;
        }

        return implode("\n", array_map(
            static fn(string $warning): string => '> **Warning:** ' . $warning,
            array_values(array_unique($warnings)),
        )) . "\n\n" . $markdown;
    }

    private function projectInferenceWarning(ConfigResolution $configResolution): string
    {
        return sprintf(
            'No flow-engine.json found; using dynamic inferred read-only scan (context: %s, include: %s, extensions: %s)',
            $configResolution->detectedContext,
            $this->csvOrFallback($configResolution->includePaths, 'none'),
            $this->csvOrFallback($configResolution->extensions, 'none')
        );
    }

    /**
     * @param array<int, \FlowEngine\Application\AppMap\ServiceInfo> $services
     * @return array<string, mixed>
     */
    private function catalogConfigResolution(array $services): array
    {
        $servicePayload = array_map(
            static fn($service): array => [
                'name' => $service->name,
                'mode' => $service->configResolution['mode'] ?? 'explicit_config',
                'detectedContext' => $service->configResolution['detectedContext'] ?? 'unknown',
                'hasConfigFile' => (bool) ($service->configResolution['hasConfigFile'] ?? false),
            ],
            $services
        );

        $modes = array_values(array_unique(array_map(
            static fn(array $item): string => $item['mode'],
            $servicePayload
        )));

        return [
            'mode' => count($modes) === 1 ? $modes[0] : 'mixed',
            'services' => $servicePayload,
        ];
    }

    /**
     * @param string[] $items
     */
    private function csvOrFallback(array $items, string $fallback): string
    {
        return $items === [] ? $fallback : implode(', ', $items);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function encodeJson(array $payload, int $flags): string
    {
        return json_encode($payload, $flags);
    }
}
