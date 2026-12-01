<?php

namespace FlowEngine\Application\AppMap;

use FlowEngine\Domain\Contracts\Flow;

/**
 * Rotas Express registradas em apps (`express()`) e routers (`express.Router()`/`Router()`) declarados no próprio arquivo.
 *
 * Só conta o que é alcançável a partir de um app não montado por outro, com o prefixo de cada `use()`. Fora do alcance: app ou router
 * recebido por parâmetro, handler inline ou embrulhado (`asyncHandler(fn)`) e caminhos com curinga ou regex.
 */
final class ExpressRouteCollector
{
    private const EXTENSIONS = ['ts', 'tsx', 'js', 'jsx'];
    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'all'];
    private const MAX_DEPTH = 10;
    private const IDENT = '[A-Za-z_$][\w$]*';

    private HandlerNodeIndex $nodes;
    private CommentStripper $stripper;
    /** @var array<string, string> caminho normalizado => arquivo */
    private array $files = [];
    /** @var array<string, array<string, mixed>|null> */
    private array $parsed = [];

    public function __construct()
    {
        $this->stripper = new CommentStripper();
    }

    /**
     * @param string[] $files
     * @return array<int, array{method: string, path: string, handler: string}>
     */
    public function collect(string $root, array $files, Flow $flow): array
    {
        $this->nodes = new HandlerNodeIndex($flow, $root);
        $this->files = [];
        $this->parsed = [];
        foreach ($files as $file) {
            $normalized = HandlerNodeIndex::normalize($file);
            if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::EXTENSIONS, true) && !str_contains($normalized, '/node_modules/')) {
                $this->files[$normalized] = $file;
            }
        }
        // A ordem do scanner muda entre máquinas; a primeira rota registrada vence, então a ordem precisa ser fixa.
        ksort($this->files, SORT_STRING);

        // Sub-app montado por outro app (`app.use('/admin', admin)`) não é raiz: herda o prefixo de quem monta.
        $mounted = [];
        foreach ($this->files as $file) {
            foreach ($this->parse($file)['mounts'] ?? [] as $mounts) {
                foreach ($mounts as [, $target]) {
                    $mounted[HandlerNodeIndex::normalize($target[0]) . '#' . $target[1]] = true;
                }
            }
        }

        $routes = [];
        foreach ($this->files as $key => $file) {
            foreach ($this->parse($file)['receivers'] ?? [] as $name => $kind) {
                if ($kind === 'app' && !isset($mounted[$key . '#' . $name])) {
                    $this->expand($file, $name, '', 0, $routes);
                }
            }
        }

        // O Express atende o primeiro handler registrado.
        $unique = [];
        foreach ($routes as $route) {
            $unique[$route['method'] . ' ' . $route['path']] ??= $route;
        }

        return array_values($unique);
    }

    /**
     * @param array<int, array{method: string, path: string, handler: string}> $routes
     */
    private function expand(string $file, string $receiver, string $prefix, int $depth, array &$routes): void
    {
        $parsed = $this->parse($file);
        if ($parsed === null || $depth > self::MAX_DEPTH) {
            return;
        }
        foreach ($parsed['routes'][$receiver] ?? [] as [$method, $path, $handler]) {
            if ($handler !== null) {
                $routes[] = ['method' => $method, 'path' => self::join($prefix, $path), 'handler' => $handler];
            }
        }
        foreach ($parsed['mounts'][$receiver] ?? [] as [$path, $target]) {
            $this->expand($target[0], $target[1], self::join($prefix, $path), $depth + 1, $routes);
        }
    }

    /**
     * @return array{
     *   receivers: array<string, string>,
     *   routes: array<string, array<int, array{0: string, 1: string, 2: ?string}>>,
     *   mounts: array<string, array<int, array{0: string, 1: array{0: string, 1: string}}>>,
     *   imports: array<string, array{file: string, name: ?string}>,
     *   default: ?string
     * }|null
     */
    private function parse(string $file): ?array
    {
        $key = HandlerNodeIndex::normalize($file);
        if (array_key_exists($key, $this->parsed)) {
            return $this->parsed[$key];
        }
        $this->parsed[$key] = null;
        $code = @file_get_contents($file);
        if ($code === false) {
            return null;
        }
        // Sem `express` no arquivo não há app nem router a declarar; poupa o strip nos projetos grandes.
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!str_contains($code, 'express')) {
            $default = self::defaultExport($code) === null ? null : self::defaultExport($this->stripper->strip($code, $extension));

            return $this->parsed[$key] = ['receivers' => [], 'routes' => [], 'mounts' => [], 'imports' => [], 'default' => $default];
        }
        $source = $this->stripper->strip($code, $extension);
        [$imports, $express, $routerFns] = $this->imports($source, $file);
        $id = self::IDENT;

        $receivers = [];
        preg_match_all("/\\b(?:const|let|var)\\s+({$id})\\s*(?::[^=;]+)?=\\s*(?:new\\s+)?({$id})(\\s*\\.\\s*Router)?\\s*\\(/", $source, $decls, PREG_SET_ORDER);
        foreach ($decls as $decl) {
            if (isset($express[$decl[2]])) {
                $receivers[$decl[1]] = ($decl[3] ?? '') === '' ? 'app' : 'router';
            } elseif (($decl[3] ?? '') === '' && isset($routerFns[$decl[2]])) {
                $receivers[$decl[1]] = 'router';
            }
        }

        preg_match_all("/\\b(?:const|let|var)\\s+({$id})\\s*(?::[^=;]+)?=\\s*require\\s*\\(\\s*['\"]express['\"]\\s*\\)\\s*(\\.\\s*Router\\s*)?\\(/", $source, $inline, PREG_SET_ORDER);
        foreach ($inline as $decl) {
            $receivers[$decl[1]] = ($decl[2] ?? '') === '' ? 'app' : 'router';
        }

        $result = ['receivers' => $receivers, 'routes' => [], 'mounts' => [], 'imports' => $imports, 'default' => self::defaultExport($source)];
        $this->parsed[$key] = $result;
        if ($receivers === []) {
            return $result;
        }

        $names = implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), array_keys($receivers)));
        $verbs = implode('|', self::VERBS);
        preg_match_all("/(?<![\\w$.])({$names})\\s*\\.\\s*({$verbs}|use|route)\\s*\\(/", SourceCalls::maskStrings($source), $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($calls as $call) {
            $receiver = $call[1][0];
            $open = $call[0][1] + strlen($call[0][0]) - 1;
            [$args, $after] = SourceCalls::arguments($source, $open) ?? [[], 0];
            if ($args === []) {
                continue;
            }
            $kind = $call[2][0];
            if ($kind === 'use') {
                $path = SourceCalls::string($args[0]) !== null ? self::path($args[0]) : '';
                // Lista ou regex de prefixos: o router não fica na raiz, e o caminho real não é estático.
                if ($path === null || ($path === '' && count($args) > 1 && preg_match('/^[\[\/]/', $args[0]) === 1)) {
                    continue;
                }
                $target = $this->mountTarget(end($args), $file, $receivers, $imports);
                if ($target !== null && $target !== [$file, $receiver]) {
                    $result['mounts'][$receiver][] = [$path, $target];
                }
                continue;
            }
            $path = self::path($args[0]);
            if ($path === null) {
                continue;
            }
            if ($kind !== 'route') {
                if (count($args) > 1) {
                    $result['routes'][$receiver][] = [self::method($kind), $path, $this->handler(end($args), $file, $imports)];
                }
                continue;
            }
            while (preg_match("/\\G\\s*\\.\\s*({$verbs})\\s*\\(/", $source, $chained, 0, $after) === 1) {
                [$chainArgs, $after] = SourceCalls::arguments($source, $after + strlen($chained[0]) - 1) ?? [[], strlen($source)];
                if ($chainArgs !== []) {
                    $result['routes'][$receiver][] = [self::method($chained[1]), $path, $this->handler(end($chainArgs), $file, $imports)];
                }
            }
        }

        return $this->parsed[$key] = $result;
    }

    /**
     * Router ou sub-app montado: variável local, nome importado ou `require('./x')` direto.
     *
     * @param array<string, string> $receivers
     * @param array<string, array{file: string, name: ?string}> $imports
     * @return array{0: string, 1: string}|null
     */
    private function mountTarget(string $expr, string $file, array $receivers, array $imports): ?array
    {
        if (isset($receivers[$expr])) {
            return [$file, $expr];
        }
        if (preg_match('/^require\s*\(\s*([\'"])(\.[^\'"]+)\1\s*\)$/', $expr, $m) === 1) {
            $binding = ['file' => $this->resolve($m[2], $file), 'name' => null];
        } else {
            $binding = $imports[$expr] ?? null;
        }
        if ($binding === null || $binding['file'] === '') {
            return null;
        }
        $target = $this->parse($binding['file']);
        $name = $binding['name'] ?? $target['default'] ?? null;
        if ($name === null || !isset($target['receivers'][$name])) {
            return null;
        }

        return [$binding['file'], $name];
    }

    /**
     * Id do nó do handler nomeado (`fn`, `mod.fn`, `Classe.metodo`); null para função inline ou chamada.
     *
     * @param array<string, array{file: string, name: ?string}> $imports
     */
    private function handler(string $expr, string $file, array $imports): ?string
    {
        $id = self::IDENT;
        $expr = (string) preg_replace('/\.bind\s*\([^()]*\)$/', '', trim($expr));
        if (preg_match("/^({$id})(?:\\.({$id}))?$/", $expr, $m) !== 1) {
            return null;
        }
        $member = $m[2] ?? null;
        $binding = $imports[$m[1]] ?? null;
        if ($binding === null) {
            $module = $this->module($file);

            return $member === null
                ? $this->nodes->find($file, $module, $m[1])
                : $this->nodes->find($file, $module . '.' . $m[1], $member);
        }
        if ($binding['file'] === '') {
            return null;
        }
        $module = $this->module($binding['file']);
        if ($member === null) {
            $name = $binding['name'] ?? $this->parse($binding['file'])['default'] ?? null;

            return $name === null ? null : $this->nodes->find($binding['file'], $module, $name);
        }
        if ($binding['name'] !== null) {
            return $this->nodes->find($binding['file'], $module . '.' . $binding['name'], $member);
        }

        // Import do módulo inteiro (`require`, `* as`, default): função exportada, ou o único método com esse nome.
        $function = $this->nodes->find($binding['file'], $module, $member);
        if ($function !== null) {
            return $function;
        }
        $methods = $this->nodes->named($binding['file'], $member);

        return count($methods) === 1 ? $methods[0] : null;
    }

    /**
     * Nomes importados de arquivos locais (arquivo vazio quando não resolve), nomes do `express` e do `Router`.
     *
     * @return array{0: array<string, array{file: string, name: ?string}>, 1: array<string, true>, 2: array<string, true>}
     */
    private function imports(string $source, string $file): array
    {
        $id = self::IDENT;
        $imports = [];
        $express = [];
        $routerFns = [];
        $bind = function (string $spec, ?string $default, ?string $namespace, string $named) use ($file, &$imports, &$express, &$routerFns, $id): void {
            $names = [];
            foreach (explode(',', $named) as $part) {
                if (preg_match("/^\\s*({$id})\\s*(?:(?:as|:)\\s*({$id}))?\\s*$/", $part, $n) === 1) {
                    $names[($n[2] ?? '') !== '' ? $n[2] : $n[1]] = $n[1];
                }
            }
            if ($spec === 'express') {
                foreach (array_filter([$default, $namespace]) as $local) {
                    $express[$local] = true;
                }
                foreach ($names as $local => $name) {
                    if ($name === 'Router') {
                        $routerFns[$local] = true;
                    }
                }
                return;
            }
            if (!str_starts_with($spec, '.')) {
                return;
            }
            $target = $this->resolve($spec, $file);
            foreach (array_filter([$default, $namespace]) as $local) {
                $imports[$local] = ['file' => $target, 'name' => null];
            }
            foreach ($names as $local => $name) {
                $imports[$local] = ['file' => $target, 'name' => $name];
            }
        };

        preg_match_all("/\\bimport\\s+(?:({$id})\\s*,?\\s*)?(?:\\*\\s*as\\s+({$id})\\s*)?(?:\\{([^}]*)\\}\\s*)?from\\s*(['\"])([^'\"]+)\\4/", $source, $esm, PREG_SET_ORDER);
        foreach ($esm as $m) {
            $bind($m[5], $m[1] !== '' ? $m[1] : null, $m[2] !== '' ? $m[2] : null, $m[3]);
        }
        preg_match_all("/\\b(?:const|let|var)\\s+(?:({$id})|\\{([^}]*)\\})\\s*=\\s*require\\s*\\(\\s*(['\"])([^'\"]+)\\3\\s*\\)(\\s*\\.\\s*{$id}(?!\\s*[\\w$(]))?/", $source, $cjs, PREG_SET_ORDER);
        foreach ($cjs as $m) {
            $property = trim((string) ($m[5] ?? ''), " \t\r\n.");
            if ($property !== '' && $m[1] !== '') {
                $bind($m[4], null, null, $property . ' as ' . $m[1]);
            } else {
                $bind($m[4], $m[1] !== '' ? $m[1] : null, null, $m[2]);
            }
        }

        return [$imports, $express, $routerFns];
    }

    /**
     * Arquivo escaneado do import relativo, com ou sem extensão, ou `index` da pasta; vazio quando não há.
     */
    private function resolve(string $spec, string $file): string
    {
        $base = HandlerNodeIndex::normalize(dirname($file)) . '/' . $spec;
        $parts = [];
        foreach (explode('/', $base) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        $base = (str_starts_with($base, '/') ? '/' : '') . implode('/', $parts);
        // TS com ESM importa `./x.js` apontando para `./x.ts`.
        $stem = (string) preg_replace('/\.(?:js|jsx|ts|tsx)$/', '', $base);
        foreach ([$base, ...array_map(static fn (string $e): string => $stem . '.' . $e, self::EXTENSIONS), ...array_map(static fn (string $e): string => $base . '/index.' . $e, self::EXTENSIONS)] as $candidate) {
            if (isset($this->files[$candidate])) {
                return $this->files[$candidate];
            }
        }

        return '';
    }

    /**
     * Módulo do arquivo como o TypeScriptParser o monta: segmentos do caminho relativo codificados.
     */
    private function module(string $file): string
    {
        $relative = (string) preg_replace('/\.(tsx?|jsx?)$/', '', $this->nodes->relative($file));

        return implode('.', array_map(
            static fn (string $s): string => str_replace(['%', '.', '~', '/'], ['%25', '%2E', '%7E', '%2F'], $s),
            explode('/', $relative),
        ));
    }

    /**
     * `:id` vira `{id}` e `:id?` vira `{id?}`; curinga, regex ou template com interpolação descartam a rota.
     */
    private static function path(string $expr): ?string
    {
        $path = SourceCalls::string($expr);
        if ($path === null || preg_match('/[*()+\[\]]/', $path) === 1) {
            return null;
        }

        return (string) preg_replace('/:(\w+)(\?)?/', '{$1$2}', $path);
    }

    /**
     * Nome exportado por `module.exports = x`, `export default x` ou `export default function x`.
     */
    private static function defaultExport(string $source): ?string
    {
        $id = self::IDENT;

        if (preg_match("/\\bexport\\s+default\\s+(?:async\\s+)?(?:function\\s*\\*?|class)\\s+({$id})/", $source, $m) === 1) {
            return $m[1];
        }

        return preg_match("/(?:\\bmodule\\.exports\\s*=|\\bexport\\s+default)\\s*({$id})\\s*;?\\s*(?:$|[\\r\\n])/", $source, $m) === 1 ? $m[1] : null;
    }

    private static function method(string $verb): string
    {
        return $verb === 'all' ? 'ANY' : strtoupper($verb);
    }

    private static function join(string $prefix, string $path): string
    {
        $joined = implode('/', array_filter([trim($prefix, '/'), trim($path, '/')], static fn (string $p): bool => $p !== ''));

        return '/' . $joined;
    }
}
