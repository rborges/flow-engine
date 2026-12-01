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
     * Arquivos que iniciam o nó-arquivo; `/app/worker.py` e `./worker.py` casam com `worker.py`.
     *
     * @param array<string, string[]> $containerScripts script citado no comando => arquivos que o citam
     * @return string[]
     */
    public static function startedBy(Node $node, array $containerScripts): array
    {
        if ($node->type() !== Node::TYPE_FILE) {
            return [];
        }

        $path = ltrim(str_replace('\\', '/', $node->class()), '/');
        $sources = [];

        foreach ($containerScripts as $script => $files) {
            $script = trim((string) $script);
            // Um caminho absoluto está sob a pasta onde o projeto foi copiado, que não se conhece.
            $isAbsolute = str_starts_with($script, '/');
            $script = ltrim(preg_replace('#^\./#', '', $script) ?? $script, '/');
            if ($script === $path
                || str_ends_with($path, '/' . $script)
                || ($isAbsolute && str_ends_with($script, '/' . $path))
            ) {
                $sources = array_merge($sources, $files);
            }
        }

        return array_values(array_unique($sources));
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
