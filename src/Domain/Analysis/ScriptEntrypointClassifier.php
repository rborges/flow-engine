<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Flow\Node;

/**
 * Classifica um nó-arquivo (script) como entrypoint HTTP ou CLI.
 *
 * Num app PHP servido por Apache/nginx, todo .php alcançável pela web é um
 * entrypoint HTTP: o usuário digita a URL e o script roda. Scripts sob diretórios
 * de linha de comando (bin/, cron/, ...) são entrypoints CLI.
 *
 * Existe para que os dois classificadores de entrypoint — o do map e o do CLI —
 * não divirjam neste ponto, como já divergiram em outros.
 */
final class ScriptEntrypointClassifier
{
    /** Diretórios convencionais de scripts executados fora do servidor web. */
    private const CLI_DIRECTORIES = ['bin/', 'cli/', 'console/', 'cron/', 'jobs/', 'scripts/'];

    /**
     * Liga cada comando de container ao arquivo do projeto que ele executa.
     *
     * Vale o primeiro caminho candidato que existe exatamente; sem nenhum, um sufixo só conta
     * quando aponta para um único arquivo (`/app/jobs/worker.py` -> `jobs/worker.py`), para que
     * `python main.py` não marque todo `main.py` de subpasta.
     *
     * @param array<int, array{paths: string[], source: string}> $commands caminhos em ordem de preferência
     * @param string[] $files caminhos relativos dos nós-arquivo
     * @return array<string, string[]> arquivo => Dockerfiles e serviços do compose que o executam
     */
    public static function resolveStarts(array $commands, array $files): array
    {
        $files = array_map(static fn(string $file): string => ltrim(str_replace('\\', '/', $file), '/'), $files);
        $known = array_fill_keys($files, true);
        $starts = [];

        foreach ($commands as $command) {
            $target = null;
            foreach ($command['paths'] as $path) {
                if (isset($known[ltrim($path, '/')]) && !str_starts_with($path, '/')) {
                    $target = $path;
                    break;
                }
            }

            if ($target === null) {
                $script = (string) end($command['paths']);
                // Caminho absoluto: sob a pasta, desconhecida, para onde o projeto foi copiado.
                $matches = array_values(array_filter(
                    $files,
                    static fn(string $file): bool => str_starts_with($script, '/')
                        ? str_ends_with($script, '/' . $file)
                        : str_ends_with($file, '/' . $script)
                ));
                if (str_starts_with($script, '/') && $matches !== []) {
                    usort($matches, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
                    $matches = count($matches) === 1 || strlen($matches[0]) > strlen($matches[1])
                        ? [$matches[0]]
                        : [];
                }
                $target = count($matches) === 1 ? $matches[0] : null;
            }

            if ($target !== null) {
                $starts[$target][] = $command['source'];
            }
        }

        return array_map(static fn(array $sources): array => array_values(array_unique($sources)), $starts);
    }

    /**
     * @param bool $startedByContainer o arquivo é o comando de um Dockerfile ou serviço do compose
     */
    public static function typeFor(Node $node, bool $startedByContainer = false): string
    {
        // Módulo Python não é servido por URL: só é entrypoint quando o parser viu código que o
        // executa como script, ou quando um container o inicia.
        if ($node->language() !== 'php') {
            $isScript = ($node->metadata()['entrypoint_type'] ?? null) === 'script';

            return $isScript || $startedByContainer ? 'cli' : 'custom';
        }

        // Em nós de arquivo, class() é o caminho relativo à raiz do projeto.
        $path = ltrim(str_replace('\\', '/', $node->class()), './');

        foreach (self::CLI_DIRECTORIES as $directory) {
            if (str_starts_with($path, $directory)) {
                return 'cli';
            }
        }

        return 'http';
    }
}
