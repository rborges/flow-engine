<?php

namespace FlowEngine\Application\CLI\Command;

use FlowEngine\Bootstrap\ProjectConfigGenerator;
use FlowEngine\Domain\Contracts\BundledLibraryScanner;

final class InitCommand implements Command
{
    private ProjectConfigGenerator $generator;

    public function __construct(
        private \FlowEngine\Console\ConsoleIO $io,
        BundledLibraryScanner $libraryScanner
    ) {
        $this->generator = new ProjectConfigGenerator($libraryScanner);
    }

    public function supports(string $command): bool
    {
        return $command === 'init';
    }

    public function handle(array $argv): void
    {
        $projectPath = $argv[2] ?? getcwd();
        $configPath = rtrim($projectPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'flow-engine.json';

        if (file_exists($configPath)) {
            $this->io->error("flow-engine.json already exists at {$configPath}");
            return;
        }

        ['config' => $config, 'excluded' => $excluded] = $this->generator->generate($projectPath);
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->io->json([
            'status' => 'ok',
            'message' => 'flow-engine.json created',
            'path' => $configPath,
        ] + ($excluded === null ? [] : [
            // O usuário precisa poder conferir o que ficou de fora, e por quê.
            'excluded' => $excluded,
        ]));
    }
}
