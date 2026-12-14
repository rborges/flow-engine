<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Flow;

/**
 * Encode/decode dos segmentos de ID de nó de TypeScript/JavaScript e Go.
 *
 * O ID usa `.` como separador de módulo e `::` antes do membro, então um nome de arquivo
 * ou diretório com esses caracteres precisa ser escapado dentro do segmento:
 *
 *  - TypeScript/JavaScript: `%XX` para `%`, `.`, `~` e `/` (`user.service` => `user%2Eservice`).
 *  - Go: `_XX` para todo byte não alfanumérico (`my-app` => `my_2Dapp`), com o prefixo
 *    `~path~.` marcando que os segmentos seguintes são o caminho do diretório.
 *
 * `decode(encode(x)) === x` para qualquer string. O decode não depende da caixa do hex
 * (`%2e` e `%2E`), mas o encode sempre emite maiúsculas: o formato do ID não muda.
 */
final class NodeIdCodec
{
    public const GO_PATH_PREFIX = '~path~.';

    public static function encodeTypeScriptSegment(string $segment): string
    {
        return str_replace(
            ['%', '.', '~', '/'],
            ['%25', '%2E', '%7E', '%2F'],
            $segment,
        );
    }

    public static function decodeTypeScriptSegment(string $segment): string
    {
        return (string) preg_replace_callback(
            '/%([0-9A-Fa-f]{2})/',
            static fn(array $match): string => chr((int) hexdec($match[1])),
            $segment,
        );
    }

    public static function encodeGoSegment(string $segment): string
    {
        // `?: '_'` keeps the id format of the original GoParser: an empty segment, and also a
        // segment that is literally "0" (falsy in PHP), encode as "_". Changing it would change
        // node ids, which NodeIdFormat::VERSION promises not to do silently.
        return preg_replace_callback(
            '/[^A-Za-z0-9]/',
            static fn(array $match): string => sprintf('_%02X', ord($match[0])),
            $segment,
        ) ?: '_';
    }

    public static function decodeGoSegment(string $segment): string
    {
        return (string) preg_replace_callback(
            '/_([0-9A-Fa-f]{2})/',
            static fn(array $match): string => chr((int) hexdec($match[1])),
            $segment,
        );
    }

    /**
     * Módulo Go de um diretório: `~path~.<seg>.<seg>[@<package>]`, o sufixo só quando o
     * pacote declarado difere do nome do diretório.
     *
     * @param string[] $directorySegments segmentos crus do caminho relativo do diretório
     */
    public static function encodeGoModule(array $directorySegments, ?string $packageSuffix = null): string
    {
        $module = self::GO_PATH_PREFIX . implode('.', array_map(self::encodeGoSegment(...), $directorySegments));

        return $packageSuffix === null ? $module : $module . '@' . self::encodeGoSegment($packageSuffix);
    }

    /**
     * Inverso de encodeGoModule para exibição: `~path~.a_2Db.c@pkg` => `~path~.a-b.c@pkg`.
     * Só decodifica depois do prefixo, que continua visível.
     */
    public static function decodeGoModule(string $module): string
    {
        if (!str_starts_with($module, self::GO_PATH_PREFIX)) {
            return $module;
        }

        return self::GO_PATH_PREFIX . self::decodeGoSegment(substr($module, strlen(self::GO_PATH_PREFIX)));
    }

    /**
     * Forma legível de um trecho de ID (classe, método ou ID inteiro) conforme a linguagem do nó.
     * Linguagens sem escape (PHP, Python...) voltam inalteradas: `_5F` ou `%2E` ali são literais.
     */
    public static function decodeForLanguage(?string $language, string $text): string
    {
        return match ($language) {
            'typescript', 'javascript' => self::decodeTypeScriptSegment($text),
            'go'                       => self::decodeGoModule($text),
            default                    => $text,
        };
    }
}
