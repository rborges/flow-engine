<?php

namespace FlowEngine\Application\AppMap;

use FlowEngine\Domain\Contracts\Flow;

/**
 * Rotas Django lidas dos `urlpatterns` dos `urls.py` escaneados, com o prefixo dos `include()`.
 *
 * Fora do alcance: routers do DRF, rotas montadas em laço ou por função, e views sem nó (CBV genérica sem verbo próprio).
 */
final class DjangoRouteCollector
{
    private const MAX_DEPTH = 10;
    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];

    private HandlerNodeIndex $nodes;
    private CommentStripper $stripper;
    /** @var array<string, string> caminho relativo sem `.py` => arquivo */
    private array $modules = [];
    /** @var array<string, array{source: string, imports: array<string, array{module: string, name: ?string}>}|null> */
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
        $this->modules = [];
        $this->parsed = [];
        $urlconfs = [];
        $settings = [];
        // A primeira rota que casa vence; a ordem do scanner muda entre máquinas.
        usort($files, static fn (string $a, string $b): int => strcmp(HandlerNodeIndex::normalize($a), HandlerNodeIndex::normalize($b)));
        foreach ($files as $file) {
            if (!str_ends_with($file, '.py')) {
                continue;
            }
            $relative = substr($this->nodes->relative($file), 0, -3);
            $this->modules[$relative] = $file;
            $base = basename($relative);
            if ($base === 'urls') {
                $urlconfs[] = $file;
            } elseif (str_starts_with($base, 'settings') || str_contains('/' . $relative, '/settings/')) {
                $settings[] = $file;
            }
        }
        if ($urlconfs === []) {
            return [];
        }

        $routes = [];
        foreach ($this->roots($urlconfs, $settings) as $file) {
            $this->walkFile($file, '', 0, $routes);
        }

        // O Django atende a primeira rota que casa.
        $unique = [];
        foreach ($routes as $route) {
            $unique[$route['method'] . ' ' . $route['path']] ??= $route;
        }

        return array_values($unique);
    }

    /**
     * `ROOT_URLCONF` quando os settings o declaram; senão, os `urls.py` que nenhum outro inclui.
     *
     * @param string[] $urlconfs
     * @param string[] $settings
     * @return string[]
     */
    private function roots(array $urlconfs, array $settings): array
    {
        // Settings de teste costumam apontar para urlconfs de teste; os demais entram todos, em ordem fixa.
        $declared = [];
        foreach ($settings as $file) {
            if (preg_match('/(?:^|\/)tests?(?:\/|_|$)/', $this->nodes->relative($file)) === 1) {
                continue;
            }
            $source = $this->stripper->strip((string) @file_get_contents($file), 'py');
            if (preg_match('/^ROOT_URLCONF\s*=\s*[\'"]([\w.]+)[\'"]/m', $source, $m) === 1) {
                $root = $this->moduleFile($m[1]);
                if ($root !== null) {
                    $declared[HandlerNodeIndex::normalize($root)] = $root;
                }
            }
        }
        if ($declared !== []) {
            ksort($declared, SORT_STRING);

            return array_values($declared);
        }

        $included = [];
        foreach ($urlconfs as $file) {
            $parsed = $this->parse($file);
            if ($parsed === null) {
                continue;
            }
            preg_match_all('/\binclude\s*\(\s*\(?\s*([^,()\[\]]+)/', $parsed['source'], $matches);
            foreach ($matches[1] as $arg) {
                $target = $this->includeTarget(trim($arg), $file, $parsed['imports']);
                if ($target !== null) {
                    $included[HandlerNodeIndex::normalize($target)] = true;
                }
            }
        }

        return array_values(array_filter($urlconfs, static fn (string $f): bool => !isset($included[HandlerNodeIndex::normalize($f)])));
    }

    /**
     * @param array<int, array{method: string, path: string, handler: string}> $routes
     */
    private function walkFile(string $file, string $prefix, int $depth, array &$routes): void
    {
        $parsed = $this->parse($file);
        if ($parsed === null || $depth > self::MAX_DEPTH) {
            return;
        }
        $source = $parsed['source'];
        $masked = SourceCalls::maskStrings($source);
        $offset = 0;
        while (preg_match('/\burlpatterns\s*\+?=\s*\[/', $masked, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $open = $m[0][1] + strlen($m[0][0]) - 1;
            $close = SourceCalls::closing($source, $open);
            if ($close === null) {
                return;
            }
            $this->walkList(substr($source, $open + 1, $close - $open - 1), $file, $parsed['imports'], $prefix, $depth, $routes);
            $offset = $close;
        }
    }

    /**
     * @param array<string, array{module: string, name: ?string}> $imports
     * @param array<int, array{method: string, path: string, handler: string}> $routes
     */
    private function walkList(string $list, string $file, array $imports, string $prefix, int $depth, array &$routes): void
    {
        foreach (SourceCalls::split($list) as $item) {
            if (preg_match('/^(path|re_path|url)\s*\(/', $item, $m) !== 1) {
                continue;
            }
            $args = SourceCalls::arguments($item, strlen($m[0]) - 1)[0] ?? [];
            $route = SourceCalls::string($args[0] ?? '');
            if ($route === null || !isset($args[1])) {
                continue;
            }
            $route = $m[1] === 'path' ? self::pathRoute($route) : self::regexRoute($route);
            if ($route === null) {
                continue;
            }
            $view = $args[1];

            if (preg_match('/^include\s*\(/', $view, $inc) === 1) {
                $incArgs = SourceCalls::arguments($view, strlen($inc[0]) - 1)[0] ?? [];
                $target = $incArgs[0] ?? '';
                if (str_starts_with($target, '[')) {
                    $this->walkList(substr($target, 1, -1), $file, $imports, $prefix . $route, $depth + 1, $routes);
                    continue;
                }
                if (str_starts_with($target, '(')) {
                    $target = SourceCalls::split(substr($target, 1, -1))[0] ?? '';
                }
                $included = $this->includeTarget($target, $file, $imports);
                if ($included !== null) {
                    $this->walkFile($included, $prefix . $route, $depth + 1, $routes);
                }
                continue;
            }

            foreach ($this->handlers($view, $file, $imports) as $method => $handler) {
                $routes[] = ['method' => $method, 'path' => '/' . ltrim($prefix . $route, '/'), 'handler' => $handler];
            }
        }
    }

    /**
     * Handlers da view por método: função vale para qualquer método; `as_view()` vale para cada verbo da classe.
     *
     * @param array<string, array{module: string, name: ?string}> $imports
     * @return array<string, string>
     */
    private function handlers(string $view, string $file, array $imports): array
    {
        if (preg_match('/^([\w.]+)\s*\.\s*as_view\s*\(/', $view, $m) === 1) {
            $target = $this->reference($m[1], $file, $imports);
            if ($target === null || count($target[1]) !== 1) {
                return [];
            }
            $class = $this->module($target[0]) . '.' . $target[1][0];
            $members = $this->nodes->members($target[0], $class);
            $mapping = (string) preg_replace('/^actions\s*=\s*/', '', SourceCalls::arguments($view, strlen($m[0]) - 1)[0][0] ?? '');
            $actions = [];
            // ViewSet do DRF: as_view({'get': 'list'}) liga o verbo à action.
            if (preg_match_all('/([\'"])(\w+)\1\s*:\s*([\'"])(\w+)\3/', $mapping, $pairs, PREG_SET_ORDER) > 0 && str_starts_with($mapping, '{')) {
                foreach ($pairs as $pair) {
                    $actions[strtolower($pair[2])] = $pair[4];
                }
            } else {
                foreach (self::VERBS as $verb) {
                    $actions[$verb] = $verb;
                }
            }
            $handlers = [];
            foreach ($actions as $verb => $action) {
                if (isset($members[$action])) {
                    $handlers[strtoupper($verb)] = $members[$action];
                }
            }

            return $handlers;
        }

        if (preg_match('/^[\w.]+$/', $view) !== 1) {
            return [];
        }
        $target = $this->reference($view, $file, $imports);
        if ($target === null || count($target[1]) !== 1) {
            return [];
        }
        $handler = $this->nodes->find($target[0], $this->module($target[0]), $target[1][0]);

        return $handler === null ? [] : ['ANY' => $handler];
    }

    /**
     * Arquivo onde o nome pontuado é definido e o que sobra dele depois do módulo.
     *
     * @param array<string, array{module: string, name: ?string}> $imports
     * @return array{0: string, 1: string[]}|null
     */
    private function reference(string $expr, string $file, array $imports): ?array
    {
        $parts = explode('.', $expr);
        $binding = $imports[$parts[0]] ?? null;
        if ($binding === null) {
            return [$file, $parts];
        }
        if ($binding['name'] !== null) {
            $symbolFile = $this->moduleFile($binding['module']);

            return $symbolFile === null ? null : [$symbolFile, [$binding['name'], ...array_slice($parts, 1)]];
        }
        $module = $binding['module'];
        $i = 1;
        while ($i < count($parts) - 1 && $this->moduleFile($module . '.' . $parts[$i]) !== null) {
            $module .= '.' . $parts[$i];
            $i++;
        }
        $moduleFile = $this->moduleFile($module);

        return $moduleFile === null || $i >= count($parts) ? null : [$moduleFile, array_slice($parts, $i)];
    }

    /**
     * @param array<string, array{module: string, name: ?string}> $imports
     */
    private function includeTarget(string $arg, string $file, array $imports): ?string
    {
        $module = SourceCalls::string($arg);
        if ($module !== null) {
            return $this->moduleFile($module);
        }
        if (preg_match('/^[\w.]+$/', $arg) !== 1) {
            return null;
        }
        $binding = $imports[explode('.', $arg)[0]] ?? null;
        if ($binding === null) {
            return null;
        }
        $module = $binding['name'] !== null ? $binding['module'] . '.' . $binding['name'] : $binding['module'];
        $rest = array_slice(explode('.', $arg), 1);

        return $this->moduleFile(implode('.', [$module, ...$rest]));
    }

    /**
     * Arquivo do módulo pontuado: o caminho relativo que termina nele (o mais curto), ou o `__init__` do pacote.
     */
    private function moduleFile(string $module): ?string
    {
        $path = str_replace('.', '/', ltrim($module, '/'));
        $best = null;
        foreach ([$path, $path . '/__init__'] as $candidate) {
            foreach ($this->modules as $relative => $file) {
                if (($relative === $candidate || str_ends_with($relative, '/' . $candidate))
                    && ($best === null || strlen($relative) < strlen($best))) {
                    $best = $relative;
                }
            }
            if ($best !== null) {
                return $this->modules[$best];
            }
        }

        return null;
    }

    /**
     * Módulo do arquivo como o PythonParser o monta: caminho relativo à raiz, pontuado.
     */
    private function module(string $file): string
    {
        return str_replace('/', '.', (string) preg_replace('/\.py$/', '', $this->nodes->relative($file)));
    }

    /**
     * @return array{source: string, imports: array<string, array{module: string, name: ?string}>}|null
     */
    private function parse(string $file): ?array
    {
        $key = HandlerNodeIndex::normalize($file);
        if (array_key_exists($key, $this->parsed)) {
            return $this->parsed[$key];
        }
        $code = @file_get_contents($file);
        if ($code === false) {
            return $this->parsed[$key] = null;
        }
        $source = $this->stripper->strip($code, 'py');

        return $this->parsed[$key] = ['source' => $source, 'imports' => $this->imports($source, $file)];
    }

    /**
     * Nome local => módulo (pontuado; relativo à raiz quando o import é relativo) e símbolo importado, se houver.
     *
     * @return array<string, array{module: string, name: ?string}>
     */
    private function imports(string $source, string $file): array
    {
        $imports = [];
        preg_match_all('/^from\s+(\.*)([\w.]*)\s+import\s+(\([^)]*\)|[^\r\n]+)/m', $source, $froms, PREG_SET_ORDER);
        foreach ($froms as [, $dots, $module, $names]) {
            if ($dots !== '') {
                $dir = dirname($this->nodes->relative($file));
                for ($level = 1; $level < strlen($dots); $level++) {
                    $dir = dirname($dir);
                }
                $base = $dir === '.' ? '' : str_replace('/', '.', $dir);
                $module = trim($base . '.' . $module, '.');
            }
            foreach (explode(',', trim($names, "() \t\r\n\\")) as $name) {
                if (preg_match('/^\s*(\w+)(?:\s+as\s+(\w+))?\s*$/', $name, $n) !== 1) {
                    continue;
                }
                $submodule = $module === '' ? $n[1] : $module . '.' . $n[1];
                $imports[$n[2] ?? $n[1]] = $this->moduleFile($submodule) !== null
                    ? ['module' => $submodule, 'name' => null]
                    : ['module' => $module, 'name' => $n[1]];
            }
        }
        preg_match_all('/^import\s+([\w.]+)(?:\s+as\s+(\w+))?\s*$/m', $source, $plain, PREG_SET_ORDER);
        foreach ($plain as $import) {
            $alias = $import[2] ?? '';
            $imports[$alias !== '' ? $alias : explode('.', $import[1])[0]] = ['module' => $alias !== '' ? $import[1] : explode('.', $import[1])[0], 'name' => null];
        }

        return $imports;
    }

    /**
     * `<int:id>` e `<slug>` viram `{id}` e `{slug}`.
     */
    private static function pathRoute(string $route): string
    {
        return (string) preg_replace('/<(?:\w+:)?(\w+)>/', '{$1}', $route);
    }

    /**
     * Regex simples de `re_path()`/`url()` em caminho: grupo nomeado vira `{nome}`, sem nome vira `{param}`.
     * Qualquer outro metacaractere (alternância, quantificador fora de grupo) descarta a rota.
     */
    private static function regexRoute(string $regex): ?string
    {
        $regex = (string) preg_replace('/^\^|(?:\$|\\\\Z)$/', '', $regex);
        $out = '';
        $length = strlen($regex);
        for ($i = 0; $i < $length; $i++) {
            $char = $regex[$i];
            if ($char === '\\') {
                $next = $regex[$i + 1] ?? '';
                if (!in_array($next, ['/', '.', '-', '_'], true)) {
                    return null;
                }
                $out .= $next;
                $i++;
            } elseif ($char === '(') {
                $close = self::groupEnd($regex, $i);
                if ($close === null || in_array($regex[$close + 1] ?? '', ['?', '*', '+', '{'], true)) {
                    return null;
                }
                $group = substr($regex, $i + 1, $close - $i - 1);
                if (preg_match('/^\?P<(\w+)>/', $group, $name) === 1) {
                    $out .= '{' . $name[1] . '}';
                } elseif (str_starts_with($group, '?')) {
                    return null;
                } else {
                    $out .= '{param}';
                }
                $i = $close;
            } elseif (str_contains('.*+?[]{}|^$)', $char)) {
                return null;
            } else {
                $out .= $char;
            }
        }

        return $out;
    }

    private static function groupEnd(string $regex, int $open): ?int
    {
        $depth = 0;
        $inClass = false;
        $length = strlen($regex);
        for ($i = $open; $i < $length; $i++) {
            $char = $regex[$i];
            if ($char === '\\') {
                $i++;
            } elseif ($inClass) {
                $inClass = $char !== ']';
            } elseif ($char === '[') {
                $inClass = true;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }
}
