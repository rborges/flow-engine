<?php

namespace FlowEngine\Application\AppMap;

/**
 * Comparação do caminho de uma chamada com o de uma rota, segmento a segmento.
 */
final class RoutePath
{
    /** Parâmetro que pode vir depois da barra final (`'/propostas/' . $id`). */
    public const TRAILING_PARAM = '{/}';

    /**
     * @return string[]
     */
    public static function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
    }

    /**
     * Literal igual a literal (sem distinguir maiúsculas) vale 2; segmento montado em tempo de execução
     * (`${x}`, `{x}`) contra `{p}` vale 1 e contra literal, 0; literal contra `{p}`, 0. `{p?}` pode faltar no fim.
     * O parâmetro da barra final só casa com `{p}`: assim uma URL base `/api/` não cai numa rota literal.
     *
     * @param string[] $call
     * @param string[] $route
     */
    public static function score(array $call, array $route): ?int
    {
        if (count($call) > count($route)) {
            return null;
        }
        $score = 0;
        foreach ($route as $i => $segment) {
            $isParam = str_starts_with($segment, '{') && str_ends_with($segment, '}');
            if (!isset($call[$i])) {
                if (!str_ends_with($segment, '?}')) {
                    return null;
                }
                continue;
            }
            $runtime = str_contains($call[$i], '{');
            if ($call[$i] === self::TRAILING_PARAM && !$isParam) {
                return null;
            }
            if ($runtime) {
                $score += $isParam ? 1 : 0;
                continue;
            }
            if ($isParam) {
                continue;
            }
            if (strcasecmp($segment, $call[$i]) !== 0) {
                return null;
            }
            $score += 2;
        }

        return $score;
    }
}
