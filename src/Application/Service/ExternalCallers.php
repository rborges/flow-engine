<?php

namespace FlowEngine\Application\Service;

use InvalidArgumentException;

/**
 * Normaliza chamadores externos (rotas ou nós chamados por outro sistema) para `{target, source, caller}`.
 */
final class ExternalCallers
{
    public const SOURCE_CONFIG = 'config';
    public const SOURCE_APPMAP = 'appmap';

    /**
     * Entradas de `entrypoints.externalCallers`: string ou `{target, caller?}`.
     *
     * Entrada inválida não lança: `flow_context` e a API leem a config, e um erro aqui derrubaria a análise
     * inteira. Ela volta com `error` e cai em `unresolvedExternalCallers`.
     *
     * @param array<int, mixed> $entries
     * @return array<int, array{target: string, source: string, caller: ?string, error?: string}>
     */
    public static function fromConfig(array $entries): array
    {
        $callers = [];
        foreach ($entries as $i => $entry) {
            if (is_array($entry)) {
                $target = $entry['target'] ?? null;
                $caller = $entry['caller'] ?? null;
            } else {
                $target = $entry;
                $caller = null;
            }

            if (!is_string($target) || trim($target) === '' || ($caller !== null && !is_string($caller))) {
                $callers[] = [
                    'target' => (string) json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'source' => self::SOURCE_CONFIG,
                    'caller' => null,
                    'error' => "entrypoints.externalCallers[{$i}] must be a non-empty string or an object {\"target\": string, \"caller\"?: string}.",
                ];
                continue;
            }

            $callers[] = ['target' => trim($target), 'source' => self::SOURCE_CONFIG, 'caller' => $caller];
        }

        return $callers;
    }

    /**
     * Chamadas do appmap que chegam a um nó deste serviço (`toService` = serviço cuja `root` é o projeto).
     *
     * @return array<int, array{target: string, source: string, caller: ?string, callerNode: ?string, inferred?: true}>
     */
    public static function fromAppMapFile(string $path, string $projectRoot): array
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($data)) {
            throw new InvalidArgumentException("Invalid appmap file: {$path}");
        }

        return self::fromAppMap($data, $projectRoot);
    }

    /**
     * @param array<string, mixed> $data payload do `appmap` (com ou sem o envelope `appmap`)
     * @return array<int, array{target: string, source: string, caller: ?string, callerNode: ?string, inferred?: true}>
     */
    public static function fromAppMap(array $data, string $projectRoot): array
    {
        $map = isset($data['appmap']) && is_array($data['appmap']) ? $data['appmap'] : $data;
        if (!isset($map['integrationEdges']) || !is_array($map['integrationEdges'])) {
            throw new InvalidArgumentException('Appmap payload has no integrationEdges.');
        }

        $service = self::serviceName($map['services'] ?? [], $projectRoot);
        $callers = [];
        foreach ($map['integrationEdges'] as $edge) {
            if (!is_array($edge) || ($edge['toService'] ?? null) !== $service || !is_string($edge['toNode'] ?? null)) {
                continue;
            }
            // Asset e linha comentada de `.env` de exemplo não são chamadas reais (mesma regra do serviceEdges).
            if (($edge['metadata']['kind'] ?? null) === 'asset' || ($edge['metadata']['commented'] ?? false) === true) {
                continue;
            }

            $callers[] = [
                'target' => $edge['toNode'],
                'source' => self::SOURCE_APPMAP,
                'caller' => is_string($edge['fromService'] ?? null) ? $edge['fromService'] : null,
                'callerNode' => is_string($edge['fromNode'] ?? null) ? $edge['fromNode'] : null,
            ] + (isset($edge['metadata']['toServiceBy']) || isset($edge['metadata']['toNodeBy']) ? ['inferred' => true] : []);
        }

        return $callers;
    }

    /**
     * Nome do serviço cuja `root` é o projeto; sem correspondência, o serviço com o nome da pasta (como o `appmap` nomeia).
     *
     * Sem nenhum dos dois lança: um appmap gerado em outro checkout não suprimiria nada, e o relatório
     * pareceria dizer que ninguém chama o projeto.
     *
     * @param mixed $services
     */
    private static function serviceName(mixed $services, string $projectRoot): string
    {
        $root = self::normalizePath($projectRoot);
        $names = [];
        foreach (is_array($services) ? $services : [] as $service) {
            if (!is_array($service) || !is_string($service['name'] ?? null)) {
                continue;
            }
            // Root relativa (o `.` do appmap --portable) nao diz onde o servico esta; resolve-la pelo cwd casaria o servico errado.
            if (is_string($service['root'] ?? null) && self::isAbsolute($service['root'])
                && self::samePath(self::normalizePath($service['root']), $root)) {
                return $service['name'];
            }
            $names[] = $service['name'];
        }

        if (in_array(basename($root), $names, true)) {
            return basename($root);
        }

        throw new InvalidArgumentException(sprintf(
            'No appmap service matches this project (root %s or name "%s"); services in the appmap: %s.',
            $root,
            basename($root),
            $names === [] ? 'none' : implode(', ', $names)
        ));
    }

    private static function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', realpath($path) ?: $path), '/');
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('#^[A-Za-z]:[\\/]#', $path) === 1;
    }

    private static function samePath(string $a, string $b): bool
    {
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($a, $b) === 0 : $a === $b;
    }
}
