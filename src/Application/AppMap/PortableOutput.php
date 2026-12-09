<?php

namespace FlowEngine\Application\AppMap;

/**
 * Rewrites a payload so it can leave the machine that produced it: paths become relative to the service root,
 * absolute paths outside every root are masked and URLs lose credentials, query values and fragment.
 *
 * Paths of literal URLs are kept, because endpoint matching needs them; a secret carried in a path is not removed.
 */
final class PortableOutput
{
    private const EXTERNAL = '<external>';
    private const EXTERNAL_IN_TEXT = '<external-path>';

    /**
     * @param array<string, mixed> $map
     * @return array<string, mixed>
     */
    public static function appmap(array $map): array
    {
        $rootsByService = [];
        $allRoots = [];
        foreach ($map['services'] ?? [] as $service) {
            if (is_string($service['root'] ?? null)) {
                $forms = self::forms($service['root']);
                $allRoots = array_merge($allRoots, $forms);
                if (is_string($service['name'] ?? null)) {
                    $rootsByService[$service['name']] = $forms;
                }
            }
        }
        $allRoots = self::longestFirst($allRoots);
        $patterns = self::patterns($allRoots);
        $rootsOf = static fn (mixed $service): array => is_string($service) ? ($rootsByService[$service] ?? []) : [];

        // Só campos de caminho são reescritos: nome, id, domínio, rotas e hostnames nunca passam por aqui.
        foreach ($map['services'] ?? [] as $i => $service) {
            $own = is_string($service['root'] ?? null) ? self::forms($service['root']) : [];
            if (is_string($service['root'] ?? null)) {
                $service['root'] = self::path($service['root'], $own, $allRoots);
            }
            if (isset($service['configResolution'])) {
                $service['configResolution'] = self::paths($service['configResolution'], $own, $allRoots);
            }
            if (is_string($service['error'] ?? null)) {
                $service['error'] = self::text($service['error'], $patterns, true);
            }
            if (is_string($service['repository'] ?? null)) {
                $service['repository'] = self::isRemote($service['repository'])
                    ? self::withoutSecrets($service['repository'])
                    : self::external($service['repository']);
            }
            if (isset($service['warnings'])) {
                $service['warnings'] = self::texts($service['warnings'], $patterns);
            }
            foreach ($service['endpoints'] ?? [] as $e => $endpoint) {
                if (is_string($endpoint['handler'] ?? null)) {
                    $service['endpoints'][$e]['handler'] = self::nodeId($endpoint['handler']);
                }
            }
            // Diferença para o cache desta máquina: só tem caminho absoluto e não descreve o código.
            unset($service['staleness']);
            $map['services'][$i] = $service;
        }

        foreach ($map['integrationEdges'] ?? [] as $i => $edge) {
            $from = $rootsOf($edge['fromService'] ?? null);
            $to = $rootsOf($edge['toService'] ?? null);
            $edge['fromFile'] = self::path($edge['fromFile'] ?? null, $from, $allRoots);
            $edge['resolvedPath'] = self::path($edge['resolvedPath'] ?? null, $to, $allRoots);
            $edge = self::nodeReferences($edge);

            if (($edge['type'] ?? null) === 'http') {
                $edge['target'] = self::withoutSecrets((string) ($edge['target'] ?? ''));
                if (isset($edge['metadata']['query'])) {
                    $edge['metadata']['query'] = self::queryNames((string) $edge['metadata']['query']);
                }
            } else {
                $edge['target'] = self::scriptTarget($edge['target'] ?? null, $to, $allRoots, $patterns);
                $edge['metadata'] = self::texts($edge['metadata'] ?? [], $patterns);
            }
            $map['integrationEdges'][$i] = $edge;
        }

        foreach ($map['inconsistencies'] ?? [] as $i => $item) {
            $isScript = array_key_exists('resolvedPath', $item) || str_starts_with((string) ($item['type'] ?? ''), 'SCRIPT_');
            if (array_key_exists('resolvedPath', $item)) {
                $item['resolvedPath'] = self::path($item['resolvedPath'], $rootsOf($item['toService'] ?? null), $allRoots);
            }
            if ($isScript && array_key_exists('target', $item)) {
                $item['target'] = self::scriptTarget($item['target'], $rootsOf($item['toService'] ?? null), $allRoots, $patterns);
            }
            // Mensagem de contrato cita rota (`/app/users`), que não é caminho de arquivo, nem com raiz `/app`.
            if (is_string($item['message'] ?? null)) {
                $item['message'] = self::text($item['message'], $isScript ? $patterns : [], $isScript);
            }
            $map['inconsistencies'][$i] = self::nodeReferences($item);
        }

        foreach ($map['warnings'] ?? [] as $i => $warning) {
            if (is_string($warning['message'] ?? null)) {
                $map['warnings'][$i]['message'] = self::text($warning['message'], $patterns, true);
            }
        }

        // O builder ordenou com caminhos absolutos; sem reordenar, duas máquinas dariam ordens diferentes.
        if (isset($map['integrationEdges'])) {
            usort($map['integrationEdges'], static fn (array $a, array $b): int =>
                self::edgeKey($a) <=> self::edgeKey($b));
        }
        if (isset($map['inconsistencies'])) {
            usort($map['inconsistencies'], static fn (array $a, array $b): int =>
                [$a['type'] ?? '', json_encode($a)] <=> [$b['type'] ?? '', json_encode($b)]);
        }

        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes same keys as the default `nodes` output
     * @return array<int, array<string, mixed>>
     */
    public static function nodes(array $nodes, string $root): array
    {
        $forms = self::longestFirst(self::forms($root));
        foreach ($nodes as $i => $node) {
            if (array_key_exists('snippet', $node)) {
                $nodes[$i]['snippet'] = null;
            }
            $nodes[$i]['file'] = self::path($node['file'] ?? null, $forms, []);
            if (is_array($node['metadata'] ?? null)) {
                $metadata = $node['metadata'];
                // Assinatura lida por texto é trecho de código: um valor padrão pode cair no tipo. A do PHP vem da AST.
                if (($node['language'] ?? 'php') !== 'php') {
                    unset($metadata['params'], $metadata['returnType']);
                }
                $metadata = self::underRoot($metadata, $forms);
                if (isset($metadata['relPath'])) {
                    $metadata['relPath'] = self::outside($metadata['relPath']);
                }
                $nodes[$i]['metadata'] = $metadata;
            }
            // Fonte incluída de fora da raiz (`../shared`) tem o caminho absoluto no id e na classe do nó de arquivo.
            if (is_string($node['id'] ?? null)) {
                $nodes[$i]['id'] = self::nodeId($node['id']);
            }
            if (isset($node['class'])) {
                $nodes[$i]['class'] = self::outside($node['class']);
            }
        }

        return $nodes;
    }

    public static function withoutSecrets(string $url): string
    {
        // Credencial sai antes do corte: senha com `#` ou `?` esconderia o `@` do corte de query e fragmento.
        // `?` ou `#` antes do `@` só é senha quando há `:` antes deles; porta seguida de query não é senha.
        $url = (string) preg_replace('~^([a-z][a-z0-9+.-]*://)(?:[^/?#]*:(?!\d{1,5}(?:[?#]|$))[^/]*@|[^/?#]*@)~i', '$1', $url);

        return (string) preg_replace('/[?#].*$/s', '', $url);
    }

    public static function queryNames(string $query): string
    {
        $names = [];
        foreach (explode('&', $query) as $pair) {
            // Segmento sem `=` pode ser o próprio segredo (`?<token>`), não um nome de parâmetro.
            if (!str_contains($pair, '=')) {
                continue;
            }
            $name = explode('=', $pair, 2)[0];
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode('&', $names);
    }

    /**
     * @param array<string, mixed> $edge
     * @return array<int, mixed>
     */
    private static function edgeKey(array $edge): array
    {
        return [
            $edge['fromService'] ?? '', $edge['fromFile'] ?? '', $edge['fromLine'] ?? 0,
            $edge['type'] ?? '', $edge['target'] ?? '',
        ];
    }

    /**
     * @return string[] the root as given and as resolved, with `/` and no trailing separator
     */
    private static function forms(string $root): array
    {
        $forms = [];
        foreach ([$root, realpath($root) ?: $root] as $form) {
            $form = rtrim(self::slashes($form), '/');
            if ($form !== '') {
                $forms[$form] = true;
            }
        }

        return array_keys($forms);
    }

    /**
     * @param string[] $forms
     * @return string[] a nested root comes before its parent
     */
    private static function longestFirst(array $forms): array
    {
        $forms = array_values(array_unique($forms));
        usort($forms, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $forms;
    }

    /**
     * A value that is a whole path: relative to the owner's root, else to the longest root that contains it,
     * else masked when it is absolute.
     *
     * @param string[] $ownerRoots
     * @param string[] $allRoots
     */
    private static function path(mixed $value, array $ownerRoots, array $allRoots): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        $normalized = self::slashes($value);
        foreach ([$ownerRoots, $allRoots] as $roots) {
            foreach ($roots as $root) {
                $relative = self::relativeTo($normalized, $root);
                if ($relative !== null) {
                    return $relative;
                }
            }
        }

        return self::isAbsolute($normalized) ? self::external($normalized) : $value;
    }

    /**
     * The token the detector read as the script: it can be a URL or carry a path glued to a flag.
     *
     * @param string[] $ownerRoots
     * @param string[] $allRoots
     * @param string[] $patterns
     */
    private static function scriptTarget(mixed $value, array $ownerRoots, array $allRoots, array $patterns): mixed
    {
        $value = self::path($value, $ownerRoots, $allRoots);

        return is_string($value) ? self::text($value, $patterns, true) : $value;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function nodeReferences(array $item): array
    {
        foreach (['fromNode', 'toNode'] as $key) {
            if (is_string($item[$key] ?? null)) {
                $item[$key] = self::nodeId($item[$key]);
            }
        }

        return $item;
    }

    private static function nodeId(string $id): string
    {
        return str_starts_with($id, 'file:') ? 'file:' . self::outside(substr($id, 5)) : $id;
    }

    /** Never relative to another service: `appmap` and `nodes` must give the same id. */
    private static function outside(mixed $value): mixed
    {
        return is_string($value) && self::isAbsolute(self::slashes($value)) ? self::external($value) : $value;
    }

    /**
     * @param string[] $ownerRoots
     * @param string[] $allRoots
     */
    private static function paths(mixed $value, array $ownerRoots, array $allRoots): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::paths($item, $ownerRoots, $allRoots);
            }

            return $value;
        }

        return self::path($value, $ownerRoots, $allRoots);
    }

    /**
     * Node metadata: only a string that sits under the root is rewritten; a route is never masked.
     *
     * @param string[] $roots
     */
    private static function underRoot(mixed $value, array $roots): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $key === 'http_path' ? $item : self::underRoot($item, $roots);
            }

            return $value;
        }
        if (!is_string($value) || !self::isAbsolute(self::slashes($value))) {
            return $value;
        }
        foreach ($roots as $root) {
            if (self::isAbsolute($root) && ($relative = self::relativeTo(self::slashes($value), $root)) !== null) {
                return $relative;
            }
        }

        return $value;
    }

    private static function relativeTo(string $path, string $root): ?string
    {
        $same = DIRECTORY_SEPARATOR === '\\' ? 'strcasecmp' : 'strcmp';
        if ($same($path, $root) === 0) {
            return '.';
        }
        $prefix = $root . '/';
        if (strlen($path) > strlen($prefix) && $same(substr($path, 0, strlen($prefix)), $prefix) === 0) {
            return ltrim(substr($path, strlen($prefix)), '/');
        }

        return null;
    }

    private static function slashes(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $unc = str_starts_with($path, '//');

        return ($unc ? '/' : '') . (string) preg_replace('#/{2,}#', '/', $path);
    }

    private static function isAbsolute(string $path): bool
    {
        return (bool) preg_match('#^(?:/|[A-Za-z]:/)#', $path);
    }

    private static function external(string $path): string
    {
        $name = basename(rtrim(self::slashes($path), '/'));

        return $name === '' ? self::EXTERNAL : self::EXTERNAL . '/' . $name;
    }

    private static function isRemote(string $repository): bool
    {
        if (preg_match('#^([a-z][a-z0-9+.-]*)://#i', $repository, $m)) {
            return strtolower($m[1]) !== 'file';
        }

        // Forma scp do git (`git@host:time/repo.git`); `C:\repos\x` não é: host tem mais de uma letra.
        return (bool) preg_match('#^(?:[^/\\\\@\s]+@)?[\w.-]{2,}:(?![/\\\\])#', $repository);
    }

    /**
     * @param string[] $roots absolute roots, longest first
     * @return string[]
     */
    private static function patterns(array $roots): array
    {
        $flags = DIRECTORY_SEPARATOR === '\\' ? 'i' : '';
        $patterns = [];
        foreach ($roots as $root) {
            // Raiz relativa é uma palavra solta: em texto livre ela casaria com o nome do serviço.
            if (!self::isAbsolute($root)) {
                continue;
            }
            $segments = array_map(static fn (string $s): string => preg_quote($s, '#'), explode('/', $root));

            // Começa e termina em fronteira de caminho: `/src` não casa com `app/src/x`, `/src2` nem `/src~old`.
            $patterns[] = '#(?<![\w./\\\\-])' . implode('[\\\\/]+', $segments)
                . '(?:[\\\\/]+([^\s\'"]*)|(?=$|[\s\'"),;]))#' . $flags;
        }

        return $patterns;
    }

    /**
     * Free text: roots become relative, URLs lose secrets and, when asked, what is left of absolute paths is masked.
     *
     * @param string[] $patterns
     */
    private static function text(string $value, array $patterns, bool $mask): string
    {
        foreach ($patterns as $pattern) {
            $value = (string) preg_replace_callback(
                $pattern,
                static fn (array $m): string => ($m[1] ?? '') === '' ? '.' : str_replace('\\', '/', $m[1]),
                $value
            );
        }

        $value = (string) preg_replace_callback(
            '#[a-z][a-z0-9+.-]*://[^\s\'"<>]+#i',
            static fn (array $m): string => $mask && stripos($m[0], 'file:') === 0
                ? self::EXTERNAL_IN_TEXT
                : self::withoutSecrets($m[0]),
            $value
        );

        if (!$mask) {
            return $value;
        }

        // Unidade do Windows: uma pasta pode ter espaço (`C:\Users\Nome Sobrenome\...`) se depois vier separador.
        $value = (string) preg_replace(
            '#(?:(?<![\w<])|(?<=\s-[A-Za-z]))[A-Za-z]:[\\\\/]+(?:[^\s\'"\\\\/]+(?: [^\s\'"\\\\/]+)*[\\\\/]+)*[^\s\'"\\\\/]*#',
            self::EXTERNAL_IN_TEXT,
            $value
        );
        $value = (string) preg_replace('#(?<![\w:/\\\\])\\\\\\\\[^\s\'"]+#', self::EXTERNAL_IN_TEXT, $value);

        // UNC escrito com `/`; o `//` de uma URL vem depois de `:`.
        $value = (string) preg_replace('#(?<![\w.:/\\\\-])//[^\s\'"/]+/[^\s\'"]*#', self::EXTERNAL_IN_TEXT, $value);

        // O caminho pode vir colado a uma opção curta (`-I/usr/include`).
        return (string) preg_replace(
            '#(?:(?<![\w./\\\\})\]-])(?<!<external>)(?<!<external-path>)|(?<=\s-[A-Za-z]))/(?=[^\s\'"/])[^\s\'"]*#',
            self::EXTERNAL_IN_TEXT,
            $value
        );
    }

    /**
     * @param string[] $patterns
     */
    private static function texts(mixed $value, array $patterns): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::texts($item, $patterns);
            }

            return $value;
        }

        return is_string($value) ? self::text($value, $patterns, true) : $value;
    }
}
