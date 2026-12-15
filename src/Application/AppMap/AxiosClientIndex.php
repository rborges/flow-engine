<?php

namespace FlowEngine\Application\AppMap;

use FlowEngine\Domain\Flow\ProjectRelativePath;

/**
 * Clientes axios de um serviço: onde são criados, a URL base e com que nome cada arquivo os enxerga.
 *
 * `url` só quando a base é texto literal; `keys` são as variáveis de ambiente que ela lê, e `fallbacks`, as URLs
 * completas escritas ao lado delas (`import.meta.env.X || 'https://...'`), menos as de desenvolvimento (`localhost`).
 *
 * @phpstan-type Base array{url: ?string, keys: string[], fallbacks: string[]}
 * @phpstan-type Client array{id: string, url: ?string, keys: string[], fallbacks: string[]}
 */
final class AxiosClientIndex
{
    public const EXTENSIONS = ['ts', 'tsx', 'js', 'jsx'];

    private const MAX_DEPTH = 5;
    private const IDENTIFIER = JsExpression::IDENTIFIER;
    private const UNKNOWN_BASE = ['url' => null, 'keys' => [], 'fallbacks' => []];
    private const AXIOS = ['id' => 'axios'] + self::UNKNOWN_BASE;

    /** @var array<string, string> caminho com `/` => código sem comentários */
    private array $sources = [];

    /** @var array<string, Client|null> `arquivo#nome exportado` => cliente */
    private array $exported = [];

    /** @var array<string, array<string, Client>> */
    private array $declared = [];

    /** @var array<string, array<string, array{string, string}>> */
    private array $imports = [];

    /** @param array<string, string> $sources Caminho absoluto => código sem comentários */
    public function __construct(private readonly string $root, array $sources)
    {
        foreach ($sources as $file => $content) {
            $this->sources[str_replace('\\', '/', $file)] = $content;
        }
    }

    /**
     * Clientes visíveis no arquivo, pelo nome local. Nome declarado de novo (outra variável, parâmetro) fica de fora:
     * não se sabe qual dos dois a chamada usa.
     *
     * @return array<string, Client>
     */
    public function clientsOf(string $file): array
    {
        $file = str_replace('\\', '/', $file);
        $clients = $this->declaredIn($file);
        foreach (array_keys($this->importsOf($file)) as $local) {
            $client = $this->importedClient($file, $local, 0);
            if ($client !== null) {
                $clients[$local] = $client;
            }
        }
        $required = $this->requiredAxios($file);

        return array_filter(
            $clients,
            fn(string $name): bool => JsExpression::declarations($name, $this->sources[$file])
                === (isset($this->declaredIn($file)[$name]) || in_array($name, $required, true) ? 1 : 0),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * @return array<string, Client> `default` para `export default axios.create(...)`
     */
    private function declaredIn(string $file): array
    {
        if (isset($this->declared[$file])) {
            return $this->declared[$file];
        }
        $content = $this->sources[$file];
        $axios = array_keys(array_filter($this->importsOf($file), static fn(array $i): bool => $i === ['axios', 'default']));
        if (!str_contains($content, '.create') || !str_contains($content, 'axios')) {
            return $this->declared[$file] = [];
        }

        $clients = [];
        $names = implode('|', [...array_map(static fn(string $n): string => preg_quote($n, '/'), $axios), 'require\s*\([^()]*\)(?:\.default)?']);
        preg_match_all(
            '/(?:(?<![\w$.])(?:const|let|var)\s+(' . self::IDENTIFIER . ')\s*(?::[^=;]+)?=\s*|\bexport\s+default\s+)(' . $names . ')\s*\.create\s*(?:<[^()]*>)?\s*\(/',
            SourceCalls::maskStrings($content),
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        );
        foreach ($matches as $match) {
            $origin = substr($content, $match[2][1], strlen($match[2][0]));
            if (!in_array($origin, $axios, true) && preg_match('/^require\s*\(\s*["\']axios["\']\s*\)/', $origin) !== 1) {
                continue; // `require` de outro pacote: o nome dele está apagado no texto mascarado.
            }
            $name = $match[1][1] >= 0 ? $match[1][0] : 'default';
            $arguments = SourceCalls::arguments($content, $match[0][1] + strlen($match[0][0]) - 1);
            $config = $arguments[0][0] ?? '';
            $lineStart = (int) strrpos("\n" . substr($content, 0, $match[0][1]), "\n");
            $isModuleScope = in_array(trim(substr($content, $lineStart, $match[0][1] - $lineStart), ' '), ['', 'export'], true)
                && !str_starts_with(substr($content, $lineStart, 1), ' ');
            $base = JsExpression::property($config, 'baseURL', $content, $isModuleScope);
            if (!$isModuleScope && (JsExpression::declarations($config, $content) > 1 || ($base !== null && JsExpression::declarations($base, $content) > 1))) {
                continue; // Não se sabe qual das declarações dá a URL base: melhor fora do que com destino suposto.
            }
            $clients[$name] = ['id' => ProjectRelativePath::for($file, $this->root) . '#' . $name]
                + ($base !== null ? $this->baseUrl($base, $file, $isModuleScope) : self::UNKNOWN_BASE);
        }

        return $this->declared[$file] = $clients;
    }

    /** @return Base */
    private function baseUrl(string $expression, string $file, bool $isModuleScope, int $depth = 0): array
    {
        $unknown = self::UNKNOWN_BASE;
        $literal = SourceCalls::string($expression);
        if ($literal !== null) {
            return ['url' => $literal] + self::UNKNOWN_BASE;
        }

        $content = $this->sources[$file];
        $environment = $this->environmentBase($expression);
        if ($environment['keys'] !== [] || $depth >= self::MAX_DEPTH) {
            return $environment;
        }
        $value = JsExpression::constant($expression, $content, $isModuleScope);
        if ($value !== null) {
            return $this->baseUrl($value, $file, $isModuleScope, $depth + 1);
        }
        // `baseURL: resolveBase()`: as variáveis que o corpo da função lê.
        if (preg_match('/^(' . self::IDENTIFIER . ')\s*\(/', $expression, $m) === 1
            && preg_match('/\bfunction\s+' . preg_quote($m[1], '/') . '\s*\([^)]*\)[^{]*/', $content, $f, PREG_OFFSET_CAPTURE) === 1
        ) {
            $open = $f[0][1] + strlen($f[0][0]);
            $close = ($content[$open] ?? '') === '{' ? SourceCalls::closing($content, $open) : null;

            return $close !== null ? $this->environmentBase(substr($content, $open, $close - $open)) : $unknown;
        }
        // `baseURL: API_URL`, importada.
        $import = $this->importsOf($file)[$expression] ?? null;
        if ($import !== null) {
            $module = $this->moduleFile($import[0], $file);

            return $module !== null && JsExpression::constant($import[1], $this->sources[$module], true) !== null
                ? $this->baseUrl($import[1], $module, true, $depth + 1)
                : $unknown;
        }
        // `baseURL: env.apiUrl`, com `env` no arquivo ou importado.
        if (preg_match('/^(' . self::IDENTIFIER . ')\.(' . self::IDENTIFIER . ')$/', $expression, $m) === 1) {
            $import = $this->importsOf($file)[$m[1]] ?? null;
            $module = $import !== null ? $this->moduleFile($import[0], $file) : $file;
            $value = $module !== null ? JsExpression::property($import[1] ?? $m[1], $m[2], $this->sources[$module], $import !== null || $isModuleScope) : null;

            return $value !== null ? $this->baseUrl($value, (string) $module, $import !== null || $isModuleScope, $depth + 1) : $unknown;
        }

        return $unknown;
    }

    /** @return Base */
    private function environmentBase(string $code): array
    {
        preg_match_all('/\b(?:import\.meta|process)\.env\.([A-Za-z_]\w*)/', $code, $m);
        $keys = array_values(array_unique($m[1]));
        sort($keys);
        preg_match_all('/(["\'`])(https?:\/\/(?!localhost\b|127\.|0\.0\.0\.0|\[::1\])[^"\'`\s$]+)\1/i', $code, $urls);

        return ['url' => null, 'keys' => $keys, 'fallbacks' => array_values(array_unique($urls[2]))];
    }

    /** @return Client|null */
    private function importedClient(string $file, string $local, int $depth): ?array
    {
        [$specifier, $name] = $this->importsOf($file)[$local] ?? ['', '*'];
        if ($name === '*') {
            return null;
        }
        if ($specifier === 'axios') {
            return $name === 'default' ? self::AXIOS : null;
        }
        $module = $this->moduleFile($specifier, $file);

        return $module !== null ? $this->exportedClient($module, $name, $depth) : null;
    }

    /** @return Client|null */
    private function exportedClient(string $file, string $name, int $depth = 0): ?array
    {
        $key = $file . '#' . $name;
        if (array_key_exists($key, $this->exported)) {
            return $this->exported[$key];
        }
        if ($depth >= self::MAX_DEPTH) {
            return null;
        }
        $this->exported[$key] = null;

        return $this->exported[$key] = $this->findExport($file, $name, $depth);
    }

    /** @return Client|null */
    private function findExport(string $file, string $name, int $depth): ?array
    {
        $content = $this->sources[$file];
        $declared = $this->declaredIn($file);
        if ($name === 'default' && preg_match('/\bexport\s+default\s+(' . self::IDENTIFIER . ')\s*(?:;|$)/m', $content, $m) === 1) {
            return $declared[$m[1]] ?? $this->importedClient($file, $m[1], $depth + 1);
        }
        if (isset($declared[$name]) && preg_match('/\bexport\s+(?:default\b|(?:const|let|var)\s+' . preg_quote($name, '/') . '\b)/', $content) === 1) {
            return $declared[$name];
        }

        // `export { api }`, `export { client as api }` e `export { default as api } from './client'`.
        preg_match_all('/\bexport\s*\{([^}]*)\}(?:\s*from\s*["\']([^"\']+)["\'])?/', $content, $lists, PREG_SET_ORDER);
        foreach ($lists as $list) {
            $original = $this->names($list[1])[$name] ?? null;
            if ($original === null) {
                continue;
            }
            if (!isset($list[2])) {
                return $declared[$original] ?? $this->importedClient($file, $original, $depth + 1);
            }
            $module = $this->moduleFile($list[2], $file);

            return $module !== null ? $this->exportedClient($module, $original, $depth + 1) : null;
        }

        preg_match_all('/\bexport\s*\*\s*from\s*["\']([^"\']+)["\']/', $content, $stars);
        foreach ($name !== 'default' ? $stars[1] : [] as $specifier) {
            $module = $this->moduleFile($specifier, $file);
            $client = $module !== null ? $this->exportedClient($module, $name, $depth + 1) : null;
            if ($client !== null) {
                return $client;
            }
        }

        return null;
    }

    /**
     * @return array<string, array{string, string}> nome local => [módulo, nome exportado (`default`, `*`)]
     */
    private function importsOf(string $file): array
    {
        if (isset($this->imports[$file])) {
            return $this->imports[$file];
        }
        $imports = [];
        $content = $this->sources[$file];
        preg_match_all('/^[ \t]*import\s+(?!type\b)([^"\';]+?)\s*from\s*["\']([^"\']+)["\']/m', $content, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $clause, $module]) {
            if (preg_match('/\{([^}]*)\}/', $clause, $list) === 1) {
                foreach ($this->names($list[1]) as $local => $name) {
                    $imports[$local] = [$module, $name];
                }
                $clause = str_replace($list[0], '', $clause);
            }
            foreach (array_filter(array_map('trim', explode(',', $clause))) as $name) {
                $isNamespace = preg_match('/^\*\s+as\s+(\S+)$/', $name, $m) === 1;
                $imports[$isNamespace ? $m[1] : $name] = [$module, $isNamespace ? '*' : 'default'];
            }
        }
        foreach ($this->requiredAxios($file) as $name) {
            $imports[$name] = ['axios', 'default'];
        }

        return $this->imports[$file] = $imports;
    }

    /** @return string[] nomes de `const axios = require('axios')`; `require('axios').create(...)` é outro cliente */
    private function requiredAxios(string $file): array
    {
        preg_match_all(
            '/\b(?:const|let|var)\s+(' . self::IDENTIFIER . ')\s*=\s*require\(\s*["\']axios["\']\s*\)(?:\.default)?(?!\s*[.(\[]|\w)/',
            $this->sources[$file],
            $required
        );

        return $required[1];
    }

    /** @return array<string, string> `a, b as c` => [a => a, c => b] */
    private function names(string $list): array
    {
        $names = [];
        foreach (explode(',', $list) as $item) {
            if (preg_match('/^\s*(' . self::IDENTIFIER . ')(?:\s+as\s+(' . self::IDENTIFIER . '))?\s*$/', $item, $m) === 1) {
                $names[$m[2] ?? $m[1]] = $m[1];
            }
        }

        return $names;
    }

    /** Arquivo do serviço que o import nomeia: relativo, ou `@/x` e `~/x` a partir de um `src` acima do arquivo. */
    private function moduleFile(string $specifier, string $from): ?string
    {
        $bases = [];
        if (str_starts_with($specifier, '.')) {
            $bases[] = dirname($from) . '/' . $specifier;
        } elseif (preg_match('/^[@~]\/(.+)$/', $specifier, $m) === 1) {
            $root = rtrim(str_replace('\\', '/', $this->root), '/');
            for ($dir = dirname($from); strlen($dir) >= strlen($root) && $dir !== dirname($dir); $dir = dirname($dir)) {
                $bases[] = $dir . '/src/' . $m[1];
                $bases[] = $dir . '/' . $m[1];
            }
        }

        foreach ($bases as $base) {
            $path = $this->normalized($base);
            foreach (['', '/index'] as $suffix) {
                foreach (['', '.ts', '.tsx', '.js', '.jsx'] as $extension) {
                    if (isset($this->sources[$path . $suffix . $extension])) {
                        return $path . $suffix . $extension;
                    }
                }
            }
        }

        return null;
    }

    private function normalized(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }
}
