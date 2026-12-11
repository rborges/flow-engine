<?php

namespace FlowEngine\Application\CLI\Command;

use FlowEngine\Application\AppMap\PortableOutput;
use FlowEngine\Bootstrap\Container;
use FlowEngine\Console\ConsoleIO;

final class NodesCommand implements Command
{
    public function __construct(
        private ConsoleIO $io
    ) {
    }

    public function supports(string $command): bool
    {
        return $command === 'nodes';
    }

    public function handle(array $argv): void
    {
        $arguments = array_slice($argv, 2);
        $options = array_values(array_filter($arguments, static fn (string $a): bool => str_starts_with($a, '--')));
        $projectPath = array_values(array_diff($arguments, $options))[0] ?? null;

        // `--portable=true` passaria despercebido e a saída sairia com caminho absoluto.
        $unknown = array_values(array_filter(
            $options,
            static fn (string $o): bool => str_starts_with($o, '--portable') && $o !== '--portable'
        ));
        if ($unknown !== []) {
            $this->io->error("Unknown option: {$unknown[0]}");
        }
        if (!$projectPath || $unknown !== []) {
            $this->io->error('Usage: flow nodes <project_path> [--portable]');
            return;
        }

        $container = new Container($projectPath);

        $nodes = $container->getNodes()->execute();

        if (in_array('--portable', $options, true)) {
            // Mesmas chaves da saída padrão, que serializa as propriedades públicas do DTO.
            $nodes = PortableOutput::nodes(
                array_map(static fn ($node): array => get_object_vars($node), $nodes),
                $projectPath
            );
        }

        $this->io->json([
            'nodes' => $nodes,
            'parseDiagnostics' => $container->parseDiagnostics(),
        ]);
    }
}
