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
 * O ID devolvido ao chamador continua o codificado: este matcher só decide se casa.
 */
final class SymbolQueryMatcher
{
    /** Separadores ignorados no passo 3. */
    private const SEPARATORS = '/[\s._\-:\\\\\/~@]+/';

    public static function matches(string $query, string $text, ?string $language = null): bool
    {
        $query = strtolower(trim($query));
        if ($query === '') {
            return false;
        }

        $raw = strtolower($text);
        if (str_contains($raw, $query)) {
            return true;
        }

        $decoded = strtolower(NodeIdCodec::decodeForLanguage($language, $text));
        if ($decoded !== $raw && str_contains($decoded, $query)) {
            return true;
        }

        $needle = self::collapse($query);

        // Consulta só de separadores ("_", "."): sem passo 3, senão casaria com tudo.
        return $needle !== '' && str_contains(self::collapse($decoded), $needle);
    }

    private static function collapse(string $text): string
    {
        return (string) preg_replace(self::SEPARATORS, '', $text);
    }
}
