<?php

namespace FlowEngine\Application\AppMap;

use FlowEngine\Domain\Contracts\Flow;

/**
 * Chamadas de cliente axios (`const api = axios.create({ baseURL })`, `api.post("orders/")`), com o cliente no
 * mesmo arquivo ou importado. Variável de ambiente na URL base vira só o nome, sem host inventado.
 */
final class AxiosCallDetector
{
    private const RUNTIME = '{*}';

    public function __construct(
        private readonly NodeLocator $locator,
        private readonly UrlClassifier $urlClassifier
    ) {
    }

    /**
     * @param array<string, string> $sources Caminho absoluto => código sem comentários (só as extensões de AxiosClientIndex)
     * @param IntegrationCall[] $configCalls URLs dos arquivos de configuração do serviço
     *
     * @return IntegrationCall[]
     */
    public function detect(Flow $flow, string $projectRoot, array $sources, array $configCalls): array
    {
        $index = new AxiosClientIndex($projectRoot, $sources);

        $calls = [];
        foreach ($sources as $file => $content) {
            $clients = $index->clientsOf($file);
            if ($clients !== []) {
                array_push($calls, ...$this->callsIn($flow, $file, $content, $clients, $configCalls));
            }
        }

        return $calls;
    }

    /**
     * @param array<string, array{id: string, url: ?string, keys: string[], fallbacks: string[]}> $clients
     * @param IntegrationCall[] $configCalls
     *
     * @return IntegrationCall[]
     */
    private function callsIn(Flow $flow, string $file, string $content, array $clients, array $configCalls): array
    {
        $names = implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), array_keys($clients)));
        $pattern = '/(?<![\w$.])(' . $names . ')\s*\??\.\s*(get|post|put|patch|delete)\b\s*/';
        if (preg_match($pattern, $content) !== 1) {
            return [];
        }

        $calls = [];
        $masked = SourceCalls::maskStrings($content);
        preg_match_all($pattern, $masked, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $open = $this->callParenthesis($masked, $match[0][1] + strlen($match[0][0]));
            $arguments = $open !== null ? SourceCalls::arguments($content, $open) : null;
            $path = $arguments !== null && $arguments[0] !== [] ? $this->pathOf($arguments[0][0], $content) : null;
            // URL completa já é registrada pela regra de URL literal.
            if ($path === null || preg_match('/^(?:https?:)?\/\//i', $path) === 1) {
                continue;
            }

            $line = substr_count($content, "\n", 0, $match[0][1]) + 1;
            [$target, $metadata] = $this->address($clients[$match[1][0]], $path, strtoupper($match[2][0]), $configCalls);
            $calls[] = new IntegrationCall(
                type: 'http',
                fromNodeId: $this->locator->locate($flow, $file, $line) ?? '::unknown',
                fromFile: $file,
                fromLine: $line,
                target: $target,
                metadata: $metadata
            );
        }

        return $calls;
    }

    /** Posição do `(` da chamada, depois do tipo genérico (`get<{ data: X }>(`) quando há um. */
    private function callParenthesis(string $masked, int $at): ?int
    {
        if (($masked[$at] ?? '') === '<') {
            $depth = 0;
            for ($length = strlen($masked); $at < $length; $at++) {
                if ($masked[$at] === '<') {
                    $depth++;
                } elseif ($masked[$at] === '>' && $masked[$at - 1] !== '=' && --$depth === 0) {
                    $at++;
                    break;
                }
            }
            $at += strspn($masked, " \t\r\n", $at);
        }

        return ($masked[$at] ?? '') === '(' ? $at : null;
    }

    /** Caminho sem a query; trecho montado em tempo de execução vira `{*}`. Null quando nada dele é literal. */
    private function pathOf(string $argument, string $content): ?string
    {
        $path = '';
        foreach ($this->concatenated($argument) as $part) {
            $text = JsExpression::literal($part, self::RUNTIME);
            if ($text === null) {
                $value = JsExpression::constant($part, $content);
                $text = $value !== null ? JsExpression::literal($value, self::RUNTIME) : null;
            }
            $path .= $text ?? self::RUNTIME;
        }
        $path = explode('#', explode('?', $path, 2)[0], 2)[0];

        return preg_match('/\w/', str_replace(self::RUNTIME, '', $path)) === 1 ? $path : null;
    }

    /** @return string[] partes de `'a/' + id + '/b'` */
    private function concatenated(string $expression): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $masked = SourceCalls::maskStrings($expression);
        for ($i = 0, $length = strlen($masked); $i < $length; $i++) {
            $depth += match ($masked[$i]) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
            if ($masked[$i] === '+' && $depth === 0) {
                $parts[] = trim(substr($expression, $start, $i - $start));
                $start = $i + 1;
            }
        }
        $parts[] = trim(substr($expression, $start));

        return $parts;
    }

    /**
     * @param array{id: string, url: ?string, keys: string[], fallbacks: string[]} $client
     * @param IntegrationCall[] $configCalls
     * @return array{string, array<string, mixed>}
     */
    private function address(array $client, string $path, string $method, array $configCalls): array
    {
        if (str_starts_with($path, self::RUNTIME)) {
            // O começo pode ser uma URL completa, e aí o axios ignora a base do cliente.
            $client = ['url' => null, 'keys' => [], 'fallbacks' => []] + $client;
        }
        $base = $client['url'] !== null ? parse_url($client['url']) : false;
        $origin = ['scheme' => '', 'host' => '', 'port' => 0];
        $kind = $client['keys'] !== [] ? 'env' : 'unknown';
        $target = $path;
        if (is_array($base)) {
            $kind = isset($base['host']) ? 'literal' : 'relative';
            $origin = ['scheme' => $base['scheme'] ?? '', 'host' => $base['host'] ?? '', 'port' => (int) ($base['port'] ?? 0)];
            // A query da base não vai para a chamada: pode ser uma chave.
            $path = rtrim($base['path'] ?? '', '/') . '/' . ltrim($path, '/');
            $target = $kind === 'relative' ? $path
                : ($origin['scheme'] !== '' ? $origin['scheme'] . ':' : '') . '//' . $origin['host']
                    . ($origin['port'] !== 0 ? ':' . $origin['port'] : '') . $path;
        } elseif ($client['keys'] !== []) {
            $origin = $this->configuredOrigin($client, $configCalls) ?? $origin;
        }
        $path = '/' . ltrim($path, '/');

        $metadata = $origin + [
            'path' => $path,
            'query' => '',
            'kind' => $this->urlClassifier->kind($origin['host'], $path),
            'httpMethod' => $method,
            'client' => $client['id'],
            'baseUrl' => $kind,
        ];
        if ($client['keys'] !== []) {
            $metadata['baseUrlKeys'] = $client['keys'];
        }

        return [$target, $metadata];
    }

    /**
     * Endereço das variáveis nos arquivos de exemplo ou ao lado delas no código; null sem nenhum ou com mais de um.
     *
     * @param array{id: string, url: ?string, keys: string[], fallbacks: string[]} $client
     * @param IntegrationCall[] $configCalls
     * @return array{scheme: string, host: string, port: int}|null
     */
    private function configuredOrigin(array $client, array $configCalls): ?array
    {
        $origins = [];
        foreach ($configCalls as $call) {
            if (in_array($call->metadata['configKey'] ?? null, $client['keys'], true) && ($call->metadata['commented'] ?? false) !== true) {
                $origin = ['scheme' => $call->metadata['scheme'], 'host' => $call->metadata['host'], 'port' => $call->metadata['port']];
                $origins[implode(' ', $origin)] = $origin;
            }
        }
        foreach ($client['fallbacks'] as $url) {
            $parts = parse_url($url);
            if (is_array($parts) && isset($parts['host'])) {
                $origin = ['scheme' => $parts['scheme'] ?? '', 'host' => $parts['host'], 'port' => (int) ($parts['port'] ?? 0)];
                $origins[implode(' ', $origin)] = $origin;
            }
        }

        return count($origins) === 1 ? reset($origins) : null;
    }
}
