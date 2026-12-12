<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Flow;

/**
 * Casamento de uma consulta de busca (flow_find, LookupNodesBySymbol) com o nome de um nó.
 *
 * O ID que o grafo guarda é o codificado (`user%2Eservice.UserService`); a consulta de quem
 * digita é o nome legível. Casa quando, nesta ordem:
 *  1. a consulta aparece no texto cru (ID colado do próprio flow_find);
 *  2. aparece no texto decodificado (`user.service` acha `user%2Eservice.UserService`);
 *  3. coincidem sem separadores e sem caixa (`verify-integrity`, `verify_integrity` e
 *     `verifyIntegrity` acham o mesmo nó).
 *
 * O ID devolvido ao chamador continua o codificado: este matcher só decide se casa — e, em
 * rank(), quão bem: exato, prefixo, substring (crua ou decodificada) e, por último, o casamento
 * colapsado (sem separadores), o mais frouxo.
 */
final class SymbolQueryMatcher
{
    /** Separadores ignorados no passo 3. */
    private const SEPARATORS = '/[\s._\-:\\\\\/~@]+/';

    public const RANK_EXACT = 0;
    public const RANK_PREFIX = 1;
    public const RANK_SUBSTRING = 2;
    public const RANK_COLLAPSED = 3;

    /** Separadores que delimitam o nome curto ao fim de um ID (`src.user.UserService`). */
    private const NAME_SEPARATORS = '/[.\\\\\/:]+/';

    public static function matches(string $query, string $text, ?string $language = null): bool
    {
        return self::rank($query, $text, $language) !== null;
    }

    /**
     * Qualidade do casamento, do melhor (0) ao mais frouxo (3); null quando não casa.
     *
     * Exato: o texto (cru ou decodificado) ou o seu nome curto é a consulta. Prefixo: começa por ela.
     * Substring: contém, no texto cru ou no decodificado. Colapsado: só casa sem separadores e sem caixa.
     */
    public static function rank(string $query, string $text, ?string $language = null): ?int
    {
        $query = strtolower(trim($query));
        if ($query === '') {
            return null;
        }

        $raw = strtolower($text);
        $decoded = strtolower(NodeIdCodec::decodeForLanguage($language, $text));
        $names = [self::shortName($raw), self::shortName($decoded)];

        if ($raw === $query || $decoded === $query || in_array($query, $names, true)) {
            return self::RANK_EXACT;
        }

        if (str_starts_with($raw, $query) || str_starts_with($decoded, $query)) {
            return self::RANK_PREFIX;
        }
        foreach ($names as $name) {
            if (str_starts_with($name, $query)) {
                return self::RANK_PREFIX;
            }
        }

        if (str_contains($raw, $query) || str_contains($decoded, $query)) {
            return self::RANK_SUBSTRING;
        }

        $needle = self::collapse($query);

        // Consulta só de separadores ("_", "."): sem passo 3, senão casaria com tudo.
        return $needle !== '' && str_contains(self::collapse($decoded), $needle) ? self::RANK_COLLAPSED : null;
    }

    private static function shortName(string $text): string
    {
        $segments = preg_split(self::NAME_SEPARATORS, $text) ?: [$text];

        return (string) end($segments);
    }

    private static function collapse(string $text): string
    {
        return (string) preg_replace(self::SEPARATORS, '', $text);
    }
}
