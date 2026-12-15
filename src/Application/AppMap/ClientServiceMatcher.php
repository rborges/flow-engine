<?php

namespace FlowEngine\Application\AppMap;

/**
 * Serviço que atende um cliente http sem host conhecido, pelas rotas que as chamadas dele têm em comum.
 *
 * Um cliente fala com um servidor só: vence o par (serviço, prefixo) que atende mais chamadas distintas. Empate,
 * uma chamada só ou menos da metade das chamadas não dão destino. Com o serviço já conhecido pelo host, só o
 * prefixo está em dúvida, e basta não haver empate.
 */
final class ClientServiceMatcher
{
    private const MIN_CALLS = 2;

    /**
     * @param array<int, array{method: string, path: string}> $calls Caminho relativo à URL base
     * @param array<string, array<int, array{method: string, path: string, handler: string}>> $endpoints por serviço
     * @return array{service: string, prefix: string}|null
     */
    public function match(array $calls, array $endpoints, bool $isServiceKnown = false): ?array
    {
        $distinct = [];
        foreach ($calls as $call) {
            $distinct[$call['method'] . ' ' . strtolower(trim($call['path'], '/'))] = [$call['method'], RoutePath::segments($call['path'])];
        }

        $best = [];
        foreach ($endpoints as $service => $routes) {
            $votes = [];
            foreach ($distinct as [$method, $segments]) {
                foreach ($this->prefixes($method, $segments, $routes) as $prefix) {
                    $votes[$prefix] = ($votes[$prefix] ?? 0) + 1;
                }
            }
            foreach ($votes as $prefix => $count) {
                $best[] = ['service' => (string) $service, 'prefix' => $prefix, 'votes' => $count];
            }
        }
        usort($best, static fn (array $a, array $b): int => $b['votes'] <=> $a['votes']);

        $first = $best[0] ?? null;
        if ($first === null || ($best[1]['votes'] ?? 0) === $first['votes']) {
            return null;
        }
        if (!$isServiceKnown && ($first['votes'] < self::MIN_CALLS || $first['votes'] * 2 < count($distinct))) {
            return null;
        }

        return ['service' => $first['service'], 'prefix' => $first['prefix'] === '/' ? '' : $first['prefix']];
    }

    /**
     * Prefixos literais que fazem a chamada casar com uma rota, com ao menos um segmento literal em comum.
     *
     * @param string[] $call
     * @param array<int, array{method: string, path: string, handler: string}> $routes
     * @return string[] sempre com `/` no começo
     */
    private function prefixes(string $method, array $call, array $routes): array
    {
        $prefixes = [];
        foreach ($routes as $route) {
            $routeMethod = strtoupper($route['method']);
            if ($routeMethod !== $method && $routeMethod !== 'ANY') {
                continue;
            }
            $segments = RoutePath::segments($route['path']);
            $extra = count($segments) - count($call);
            if ($extra < 0) {
                continue;
            }
            $prefix = '/' . implode('/', array_slice($segments, 0, $extra));
            if (!str_contains($prefix, '{') && (RoutePath::score($call, array_slice($segments, $extra)) ?? 0) >= 2) {
                $prefixes[$prefix] = true;
            }
        }

        return array_keys($prefixes);
    }
}
