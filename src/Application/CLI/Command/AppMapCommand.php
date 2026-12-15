<?php

namespace FlowEngine\Application\CLI\Command;

use FlowEngine\Application\AppMap\ApplicationMapBuilder;
use FlowEngine\Application\AppMap\OpenApiContractParser;
use FlowEngine\Application\AppMap\PortableOutput;
use FlowEngine\Bootstrap\CatalogServiceBuilder;
use FlowEngine\Bootstrap\InfraServices;
use FlowEngine\Console\ConsoleIO;

final class AppMapCommand implements Command
{
    public function __construct(
        private ConsoleIO $io
    ) {
    }

    public function supports(string $command): bool
    {
        return $command === 'appmap';
    }

    public function handle(array $argv): void
    {
        $catalog = $this->extractOption($argv, '--catalog');
        $portable = in_array('--portable', $argv, true);

        // `--portable=true` passaria despercebido e o mapa sairia com caminho absoluto e valor de query.
        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--portable=')) {
                $this->io->error("Unknown option: {$arg}. Use --portable without a value.");
                return;
            }
        }

        $entries = $catalog !== null
            ? $this->loadCatalogEntries($catalog)
            : array_map(
                fn($p) => [
                    'path' => $p,
                    'name' => null,
                    'hostnames' => [],
                    'contractEndpoints' => null,
                    'docker' => [
                        'composeFiles' => [],
                        'dockerfiles' => [],
                        'envFiles' => [],
                        'serviceNames' => [],
                    ],
                ],
                array_values(array_filter(array_slice($argv, 2), fn($p) => $p !== '' && !str_starts_with($p, '--')))
            );

        // Um serviço só não tem mapa entre serviços, mas é a unidade de um snapshot portável.
        if (count($entries) < ($portable ? 1 : 2)) {
            $this->io->error('Usage: flow appmap <project_path_a> <project_path_b> [project_path_c ...]');
            $this->io->info('Or:    flow appmap --catalog=flow-services.json');
            $this->io->info('Or:    flow appmap <project_path> --portable');
            $this->io->info('A project without flow-engine.json is scanned with the configuration `init` would create.');
            return;
        }

        $services = (new CatalogServiceBuilder())->buildFromEntries($entries);

        $builder = new ApplicationMapBuilder();
        $map = $builder->build($services);
        if ($portable) {
            $map = PortableOutput::appmap($map);
        }

        $this->io->json([
            'status' => 'ok',
            'appmap' => $map,
        ], false); // raiz fechada pelo schema publicado; warnings de análise vão para stderr

        // Mapa parcial: o JSON sai, mas stderr e o exit code avisam quem automatiza.
        foreach ($services as $service) {
            if ($service->failedAnalysis()) {
                $this->io->error("Service {$service->name} failed analysis: {$service->error}");
            }
        }
    }

    private function extractOption(array $argv, string $prefix): ?string
    {
        foreach ($argv as $arg) {
            if (str_starts_with($arg, $prefix . '=')) {
                return substr($arg, strlen($prefix) + 1);
            }
        }

        return null;
    }

    private function loadCatalogEntries(string $catalogPath): array
    {
        return (new InfraServices())->resolveCatalogServices()->enrichedEntries($catalogPath);
    }
}
