<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeFactory;
use FlowEngine\Domain\Flow\NodeIdCodec;
use FlowEngine\Domain\Flow\UnresolvedCall;

/**
 * GoParser (prototype)
 *
 * Best-effort, line-based parser for Go source files:
 * - Collects exported package-level functions and struct methods (uppercase first letter)
 * - Detects net/http and Gin HTTP handler registrations as metadata
 * - Resolves calls to functions of the same package (any file of the directory), to functions of
 *   imported packages of the module (go.mod) and to methods of receivers with a known type
 * - Records calls it cannot prove as UnresolvedCall
 *
 * Node ID pattern:
 *   go:~path~.relative.directory::FuncName
 *   go:~path~.relative.directory.ReceiverType::MethodName
 * Root-level files retain the declared package name.
 *
 * @phpstan-type GoTypeRef array{pkg: string, type: string}
 * @phpstan-type GoDecl array{
 *     file: string, package: string, pkgKey: string, nodes: Node[],
 *     funcs: array<string, string>, methods: array<string, array<string, string>>,
 *     types: array<string, true>, fields: array<string, array<string, string>>,
 *     returns: array<string, string[]>, imports: array<string, string>, lines: string[]
 * }
 */
final class GoParser implements FileParser, ProjectScopeAware
{
    /** Predeclared types: a receiver of one of them is never a project type. */
    private const BUILTIN_TYPES = [
        'bool', 'byte', 'complex64', 'complex128', 'error', 'float32', 'float64', 'int', 'int8', 'int16',
        'int32', 'int64', 'rune', 'string', 'uint', 'uint8', 'uint16', 'uint32', 'uint64', 'uintptr', 'any',
    ];

    /** Keywords that may precede `(`; never a call. */
    private const KEYWORDS = ['func', 'if', 'for', 'switch', 'return', 'select', 'go', 'defer', 'case', 'range', 'interface', 'struct', 'map', 'chan'];

    private const EXTERNAL = 'external';

    /** @var string[]|null Scanned .go files; null until the repository hands the scan over */
    private ?array $scopeFiles = null;

    /** @var array<string, GoDecl> file => declarations */
    private array $declCache = [];

    /** @var array<string, array{funcs: array<string, string>, methods: array<string, array<string, string>>, types: array<string, true>, fields: array<string, array<string, array{0: string, 1: string}>>, returns: array<string, array{0: string[], 1: string}>}>|null */
    private ?array $packages = null;

    /** @var array<string, string>|null directory => package key of its non-test package */
    private ?array $directoryPackages = null;

    private ?string $modulePath = null;

    private bool $moduleRead = false;

    private \Closure $realpath;
    private ?string $resolvedRoot = null;
    /** @var array<string, string> file => resolved path, kept for one analysis (one parse() without the scan) */
    private array $resolvedFiles = [];

    /** @param (\Closure(string): (string|false))|null $realpath Replaces realpath() (tests count calls). */
    public function __construct(
        private readonly NodeFactory $nodeFactory,
        private readonly ?string $projectRoot = null,
        ?\Closure $realpath = null,
    )
    {
        $this->realpath = $realpath ?? static fn(string $path): string|false => realpath($path);
    }

    /**
     * Calls resolve only to Go files of the analysis: the per-file cache fingerprints exactly these.
     */
    public function restrictToProjectFiles(array $files): void
    {
        $this->scopeFiles = array_values(array_filter(
            $files,
            static fn(string $file): bool => str_ends_with(strtolower($file), '.go')
        ));
        $this->declCache = [];
        $this->resolvedFiles = [];
        $this->packages = null;
        $this->directoryPackages = null;
        $this->moduleRead = false;
        $this->modulePath = null;
    }

    /**
     * @return array{nodes: Node[], edges: Edge[], unresolved: UnresolvedCall[]}
     */
    public function parse(string $file): array
    {
        if ($this->scopeFiles === null) {
            // Without the scan nothing says the file is unchanged since the last parse.
            $this->declCache = [];
            $this->resolvedFiles = [];
        }
        $decl = $this->declarations($file);
        if ($decl === null) {
            return ['nodes' => [], 'edges' => [], 'unresolved' => []];
        }

        if ($this->scopeFiles === null) {
            // Without the scan, only this file is known.
            $this->packages = null;
            $this->directoryPackages = null;
            $this->indexPackages([$decl]);
        } elseif ($this->packages === null) {
            $this->indexPackages(array_values(array_filter(array_map($this->declarations(...), $this->scopeFiles))));
        }

        $unresolved = [];
        $edges = $this->collectEdges($decl, $unresolved);

        return ['nodes' => $decl['nodes'], 'edges' => $edges, 'unresolved' => $unresolved];
    }

    /**
     * @param GoDecl[] $decls
     */
    private function indexPackages(array $decls): void
    {
        $this->packages = [];
        $this->directoryPackages = [];
        foreach ($decls as $decl) {
            $key = $decl['pkgKey'];
            $package = $this->packages[$key] ?? ['funcs' => [], 'methods' => [], 'types' => [], 'fields' => [], 'returns' => []];
            $package['funcs'] += $decl['funcs'];
            foreach ($decl['methods'] as $type => $methods) {
                $package['methods'][$type] = ($package['methods'][$type] ?? []) + $methods;
            }
            $package['types'] += $decl['types'];
            foreach ($decl['fields'] as $type => $fields) {
                foreach ($fields as $field => $raw) {
                    $package['fields'][$type][$field] = [$raw, $decl['file']];
                }
            }
            foreach ($decl['returns'] as $func => $types) {
                $package['returns'][$func] = [$types, $decl['file']];
            }
            $this->packages[$key] = $package;

            $directory = dirname($this->resolvedFile($decl['file']));
            if (!str_ends_with($decl['package'], '_test') || !isset($this->directoryPackages[$directory])) {
                $this->directoryPackages[$directory] = $key;
            }
        }
    }

    /**
     * @return GoDecl|null
     */
    private function declarations(string $file): ?array
    {
        if (isset($this->declCache[$file])) {
            return $this->declCache[$file];
        }

        $content = @file_get_contents($file);
        if ($content === false) {
            return null;
        }

        $lines = preg_split("/\r\n|\n|\r/", $content);
        if (!is_array($lines)) {
            return null;
        }

        $nodes   = [];
        $package = 'main';
        $funcs   = [];
        $methods = [];
        $types   = [];
        $fields  = [];
        $returns = [];
        $imports = [];
        $inImportBlock = false;
        $struct = null;

        /**
         * Handler metadata indexed by handler function name.
         * Populated from http.HandleFunc("/path", HandlerName) and Gin routes.
         * This avoids relying on line ordering (registrations are often inside
         * setup functions that appear before the handler definitions).
         *
         * @var array<string, array<string, mixed>>
         */
        $handlerMeta = [];

        foreach ($lines as $line) {
            $trim = trim($line);
            if (preg_match(
                '/\bhttp\.HandleFunc\s*\(\s*["\']([^"\']+)["\']\s*,\s*([A-Z][A-Za-z0-9_]*)\s*\)/',
                $trim,
                $m
            )) {
                $handlerMeta[$m[2]] = ['http_path' => $m[1]];
            } elseif (preg_match(
                '/\.\s*(GET|POST|PUT|DELETE|PATCH)\s*\(\s*["\']([^"\']+)["\']\s*,\s*([A-Z][A-Za-z0-9_]*)\s*\)/',
                $trim,
                $m
            )) {
                $handlerMeta[$m[3]] = [
                    'http_method' => $m[1],
                    'http_path'   => $m[2],
                ];
            }
        }

        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $trim   = trim($line);

            if (preg_match('/^package\s+([a-z][a-z0-9_]*)/', $trim, $m)) {
                $package = $m[1];
                continue;
            }

            if ($inImportBlock) {
                if ($trim === ')') {
                    $inImportBlock = false;
                } else {
                    $this->recordImport($trim, $imports);
                }
                continue;
            }
            if (preg_match('/^import\s*\($/', $trim)) {
                $inImportBlock = true;
                continue;
            }
            if (preg_match('/^import\s+(.+)$/', $trim, $m)) {
                $this->recordImport($m[1], $imports);
                continue;
            }

            if ($struct !== null) {
                if (str_starts_with($trim, '}')) {
                    $struct = null;
                } elseif (preg_match('/^([A-Za-z_]\w*(?:\s*,\s*[A-Za-z_]\w*)*)\s+([^\s`]+)/', $trim, $m)) {
                    foreach (preg_split('/\s*,\s*/', $m[1]) ?: [] as $field) {
                        $fields[$struct][$field] = $m[2];
                    }
                }
                continue;
            }

            if (preg_match('/^type\s+([A-Za-z_]\w*)(?:\[[^\]]*\])?\s+(struct\s*\{\s*(\})?)?/', $trim, $m)) {
                $types[$m[1]] = true;
                if (isset($m[2]) && $m[2] !== '' && !isset($m[3])) {
                    $struct = $m[1];
                }
                continue;
            }

            if (!str_starts_with($trim, 'func')) {
                continue;
            }

            $signature = $this->signature($trim);
            if ($signature !== null && $signature['name'] !== null) {
                $returns[$signature['name']] = $signature['returns'];
            }

            // Method: func (r *ReceiverType) MethodName(
            if (preg_match('/^func\s+\(\w+\s+\*?([A-Za-z0-9_]+)\)\s+([A-Z][A-Za-z0-9_]*)\s*\(/', $trim, $m)) {
                $className = $this->moduleName($file, $package) . '.' . $m[1];
                $node      = $this->nodeFactory->create($className, $m[2], $file, $lineNo, 'go', $handlerMeta[$m[2]] ?? null);
                $nodes[]   = $node;
                $methods[$m[1]][$m[2]] = $node->id();
                continue;
            }

            // Program entrypoint: `func main()` of `package main` (the only unexported function we model).
            if ($package === 'main' && preg_match('/^func\s+main\s*\(\s*\)/', $trim)) {
                $node    = $this->nodeFactory->create($this->moduleName($file, $package), 'main', $file, $lineNo, 'go', ['entrypoint_type' => 'cli']);
                $nodes[] = $node;
                $funcs['main'] = $node->id();
                continue;
            }

            // Exported package function: func FuncName(
            if (preg_match('/^func\s+([A-Z][A-Za-z0-9_]*)\s*\(/', $trim, $m)) {
                $node    = $this->nodeFactory->create($this->moduleName($file, $package), $m[1], $file, $lineNo, 'go', $handlerMeta[$m[1]] ?? null);
                $nodes[] = $node;
                $funcs[$m[1]] = $node->id();
            }
        }

        return $this->declCache[$file] = [
            'file'    => $file,
            'package' => $package,
            'pkgKey'  => dirname($this->resolvedFile($file)) . '|' . $package,
            'nodes'   => $nodes,
            'funcs'   => $funcs,
            'methods' => $methods,
            'types'   => $types,
            'fields'  => $fields,
            'returns' => $returns,
            'imports' => $imports,
            'lines'   => $lines,
        ];
    }

    /**
     * @param array<string, string> $imports alias => import path
     */
    private function recordImport(string $spec, array &$imports): void
    {
        if (!preg_match('/^(?:([A-Za-z_]\w*|\.)\s+)?"([^"]+)"/', trim($spec), $m)) {
            return;
        }
        $alias = $m[1] !== '' ? $m[1] : basename($m[2]);
        if ($alias === '_' || $alias === '.') {
            return;
        }
        $imports[$alias] = $m[2];
    }

    /**
     * Name, receiver, parameters and result types of a `func` line. Null when it is not a
     * named function.
     *
     * @return array{name: ?string, receiver: ?array{0: ?string, 1: string}, params: array<string, string>, returns: string[], bodyStart: ?int}|null
     */
    private function signature(string $code): ?array
    {
        $receiver = null;
        $rest = $code;
        if (preg_match('/^func\s*\((?:(\w+)\s+)?\*?(\w+)(?:\[[^\]]*\])?\)\s*/', $code, $m)) {
            $receiver = [$m[1] !== '' ? $m[1] : null, $m[2]];
            $rest = substr($code, strlen($m[0]));
        } elseif (preg_match('/^func\s+/', $code, $m)) {
            $rest = substr($code, strlen($m[0]));
        } else {
            return null;
        }

        if (!preg_match('/^(\w+)\s*(?:\[[^\]]*\])?\s*\(/', $rest, $m)) {
            return null;
        }
        $name = $m[1];
        $open = strlen($m[0]) - 1;
        $close = $this->closingParen($rest, $open);
        if ($close === null) {
            // Parameters continue on the next lines: their types are not read.
            return ['name' => $name, 'receiver' => $receiver, 'params' => [], 'returns' => [], 'bodyStart' => null];
        }

        $params = $this->parameters(substr($rest, $open + 1, $close - $open - 1));
        $after = substr($rest, $close + 1);
        $brace = strpos($after, '{');
        $resultText = trim($brace === false ? $after : substr($after, 0, $brace));
        $returns = [];
        if (str_starts_with($resultText, '(')) {
            $end = $this->closingParen($resultText, 0);
            $inner = $end === null ? '' : substr($resultText, 1, $end - 1);
            foreach ($this->splitTopLevel($inner) as $part) {
                $tokens = preg_split('/\s+/', trim($part)) ?: [];
                $returns[] = (string) end($tokens);
            }
        } elseif ($resultText !== '') {
            $returns[] = $resultText;
        }

        return [
            'name'      => $name,
            'receiver'  => $receiver,
            'params'    => $params,
            'returns'   => $returns,
            'bodyStart' => $brace === false ? null : (strlen($code) - strlen($after) + $brace),
        ];
    }

    /**
     * `a, b int, c *Repo` => [a => int, b => int, c => *Repo]; unnamed parameters are dropped.
     *
     * @return array<string, string>
     */
    private function parameters(string $list): array
    {
        $params = [];
        $pending = null;
        foreach (array_reverse($this->splitTopLevel($list)) as $part) {
            $part = trim($part);
            if (preg_match('/^([A-Za-z_]\w*)\s+(.+)$/', $part, $m)) {
                $pending = trim($m[2]);
                $params[$m[1]] = $pending;
            } elseif ($pending !== null && preg_match('/^[A-Za-z_]\w*$/', $part)) {
                $params[$part] = $pending;
            }
        }

        return $params;
    }

    /**
     * @return string[]
     */
    private function splitTopLevel(string $list): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        $length = strlen($list);
        for ($i = 0; $i < $length; $i++) {
            $char = $list[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if (trim($current) !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    private function closingParen(string $text, int $open): ?int
    {
        $depth = 0;
        $length = strlen($text);
        for ($i = $open; $i < $length; $i++) {
            if ($text[$i] === '(') {
                $depth++;
            } elseif ($text[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @param GoDecl $decl
     * @param UnresolvedCall[] $unresolved
     * @return Edge[]
     */
    private function collectEdges(array $decl, array &$unresolved): array
    {
        $edges = [];
        $currentNodeId = null;
        $inFunc = false;
        $opened = false;
        $depth = 0;
        /** @var array<string, GoTypeRef|string|null> $locals variable => type (EXTERNAL: outside the project; null: unknown) */
        $locals = [];
        $state = ['raw' => false, 'block' => false];

        foreach ($decl['lines'] as $idx => $line) {
            $code = $this->codeOf($line, $state);
            $trim = trim($code);

            // gofmt puts a declaration at column 0; an indented `func` is a function literal.
            if (preg_match('/^func\b/', $code)) {
                $signature = $this->signature($trim);
                $currentNodeId = $this->nodeIdOf($signature, $decl);
                $inFunc = true;
                $opened = false;
                $depth = 0;
                $locals = [];
                if ($signature !== null) {
                    foreach ($signature['params'] as $name => $type) {
                        $locals[$name] = $this->resolveType($type, $decl);
                    }
                    if ($signature['receiver'] !== null && $signature['receiver'][0] !== null) {
                        $locals[$signature['receiver'][0]] = ['pkg' => $decl['pkgKey'], 'type' => $signature['receiver'][1]];
                    }
                }
                $bodyStart = $signature['bodyStart'] ?? strpos($trim, '{');
                $trim = $bodyStart === false || $bodyStart === null ? '' : substr($trim, $bodyStart);
            } elseif (!$inFunc) {
                continue;
            }

            $opens = substr_count($trim, '{');
            $depth += $opens - substr_count($trim, '}');
            $opened = $opened || $opens > 0;

            if ($currentNodeId !== null && $trim !== '') {
                $this->bindLocals($trim, $decl, $locals);
                foreach ($this->callsInLine($trim, $decl, $locals) as $call) {
                    if (isset($call['to'])) {
                        if ($call['to'] !== $currentNodeId) {
                            $edges[] = new Edge($currentNodeId, $call['to'], $call['method'], 'go_call', Edge::RESOLVED, $idx + 1);
                        }
                    } else {
                        $unresolved[] = new UnresolvedCall($currentNodeId, $call['method'], $decl['file'], $idx + 1, $call['receiver'], 'go');
                    }
                }
            }

            if ($opened && $depth <= 0) {
                $inFunc = false;
                $currentNodeId = null;
            }
        }

        return $edges;
    }

    /**
     * @param array{name: ?string, receiver: ?array{0: ?string, 1: string}}|null $signature
     * @param GoDecl $decl
     */
    private function nodeIdOf(?array $signature, array $decl): ?string
    {
        if ($signature === null || $signature['name'] === null) {
            return null;
        }
        if ($signature['receiver'] !== null) {
            return $decl['methods'][$signature['receiver'][1]][$signature['name']] ?? null;
        }

        return $decl['funcs'][$signature['name']] ?? null;
    }

    /**
     * `var x T`, `var x = expr`, `x := expr` and `a, b := f()` give the names a type. A later
     * `x = y` keeps it: Go variables do not change type.
     *
     * @param GoDecl $decl
     * @param array<string, GoTypeRef|string|null> $locals
     */
    private function bindLocals(string $code, array $decl, array &$locals): void
    {
        $code = trim($code);
        if (preg_match('/^var\s+([A-Za-z_]\w*)\s+([^=]+?)\s*(?:=.*)?$/', $code, $m)) {
            $locals[$m[1]] = $this->resolveType($m[2], $decl);
            return;
        }
        if (preg_match('/^var\s+([A-Za-z_]\w*)\s*=\s*(.+)$/', $code, $m)) {
            $locals[$m[1]] = $this->typesOf($m[2], $decl, 1)[0];
            return;
        }
        if (preg_match('/^for\s+([A-Za-z_]\w*)(?:\s*,\s*([A-Za-z_]\w*))?\s*:=/', $code, $m)) {
            $locals[$m[1]] = null;
            if (isset($m[2]) && $m[2] !== '') {
                $locals[$m[2]] = null;
            }
            return;
        }
        if (preg_match('/^([A-Za-z_]\w*(?:\s*,\s*[A-Za-z_]\w*)*)\s*:=\s*(.+)$/', $code, $m)) {
            $names = preg_split('/\s*,\s*/', $m[1]) ?: [];
            $types = $this->typesOf($m[2], $decl, count($names));
            foreach ($names as $i => $name) {
                if ($name !== '_') {
                    $locals[$name] = $types[$i] ?? null;
                }
            }
        }
    }

    /**
     * Types of the values an expression yields, one per name on the left.
     *
     * @param GoDecl $decl
     * @return array<int, GoTypeRef|string|null>
     */
    private function typesOf(string $rhs, array $decl, int $count): array
    {
        $rhs = trim($rhs);
        $unknown = array_fill(0, $count, null);

        if (preg_match('/^&?([A-Za-z_]\w*(?:\.[A-Za-z_]\w*)?)\s*\{/', $rhs, $m)
            || preg_match('/^new\(\s*([A-Za-z_]\w*(?:\.[A-Za-z_]\w*)?)\s*\)$/', $rhs, $m)
            || preg_match('/\.\(\s*\*?([A-Za-z_]\w*(?:\.[A-Za-z_]\w*)?)\s*\)$/', $rhs, $m)
        ) {
            return [$this->resolveType($m[1], $decl)] + $unknown;
        }
        if (preg_match('/^["`\'0-9]/', $rhs)) {
            return array_fill(0, $count, self::EXTERNAL);
        }
        if (!preg_match('/^([A-Za-z_]\w*)(?:\.([A-Za-z_]\w*))?\s*\(/', $rhs, $m)) {
            return $unknown;
        }

        if (isset($m[2]) && $m[2] !== '') {
            if (!isset($decl['imports'][$m[1]])) {
                return $unknown;
            }
            $pkgKey = $this->packageOfImport($decl['imports'][$m[1]]);
            if ($pkgKey === self::EXTERNAL) {
                return array_fill(0, $count, self::EXTERNAL);
            }
            $func = $m[2];
        } else {
            $pkgKey = $decl['pkgKey'];
            $func = $m[1];
        }

        $declared = $pkgKey === null ? null : ($this->packages[$pkgKey]['returns'][$func] ?? null);
        if ($declared === null) {
            return $unknown;
        }
        $origin = $this->declCache[$declared[1]] ?? null;
        $types = [];
        for ($i = 0; $i < $count; $i++) {
            $types[] = isset($declared[0][$i]) && $origin !== null ? $this->resolveType($declared[0][$i], $origin) : null;
        }

        return $types;
    }

    /**
     * A type as written in the file of $decl: a project type, EXTERNAL, or null when unknown.
     *
     * @param GoDecl $decl
     * @return GoTypeRef|string|null
     */
    private function resolveType(string $raw, array $decl): array|string|null
    {
        $raw = trim(ltrim(trim($raw), '*'));
        $raw = (string) preg_replace('/\[.*\]$/', '', $raw);
        if (!preg_match('/^([A-Za-z_]\w*)(?:\.([A-Za-z_]\w*))?$/', $raw, $m)) {
            // Slices, maps, channels, func types and literals have no project methods.
            return self::EXTERNAL;
        }

        if (isset($m[2]) && $m[2] !== '') {
            if (!isset($decl['imports'][$m[1]])) {
                return null;
            }
            $pkgKey = $this->packageOfImport($decl['imports'][$m[1]]);
            if ($pkgKey === self::EXTERNAL) {
                return self::EXTERNAL;
            }

            return $pkgKey === null ? null : ['pkg' => $pkgKey, 'type' => $m[2]];
        }

        $package = $this->packages[$decl['pkgKey']] ?? null;
        if (isset($package['types'][$m[1]]) || isset($package['methods'][$m[1]])) {
            return ['pkg' => $decl['pkgKey'], 'type' => $m[1]];
        }

        return in_array($m[1], self::BUILTIN_TYPES, true) ? self::EXTERNAL : null;
    }

    /**
     * Package key of an import path: EXTERNAL outside the module, null inside it but not scanned.
     */
    private function packageOfImport(string $importPath): ?string
    {
        $module = $this->modulePath();
        if ($module === null || $this->projectRoot === null) {
            return self::EXTERNAL;
        }
        if ($importPath !== $module && !str_starts_with($importPath, $module . '/')) {
            return self::EXTERNAL;
        }

        $relative = substr($importPath, strlen($module));
        $directory = $this->resolvedRoot() . $relative;

        return $this->directoryPackages[$directory] ?? null;
    }

    private function modulePath(): ?string
    {
        if (!$this->moduleRead) {
            $this->moduleRead = true;
            $content = $this->projectRoot === null ? false : @file_get_contents($this->projectRoot . '/go.mod');
            if (is_string($content) && preg_match('/^\s*module\s+"?([^\s"]+)"?/m', $content, $m)) {
                $this->modulePath = $m[1];
            }
        }

        return $this->modulePath;
    }

    /**
     * @param GoDecl $decl
     * @param array<string, GoTypeRef|string|null> $locals
     * @return array<int, array{method: string, to?: string, receiver: string}>
     */
    private function callsInLine(string $code, array $decl, array $locals): array
    {
        if (!preg_match_all('/([A-Za-z_]\w*(?:\s*\.\s*[A-Za-z_]\w*)*)\s*\(/', $code, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $calls = [];
        foreach ($matches[1] as [$chain, $offset]) {
            $segments = preg_split('/\s*\.\s*/', $chain) ?: [];
            $method = (string) array_pop($segments);
            $before = $offset > 0 ? $code[$offset - 1] : '';

            if ($before === '.') {
                // Call on the value of an expression: `build().Run()`, `items[0].Save()`.
                if ($this->isExported($method)) {
                    $calls[] = ['method' => $method, 'receiver' => $this->receiverBefore($code, $offset - 1) . ($segments === [] ? '' : '.' . implode('.', $segments))];
                }
                continue;
            }

            if ($segments === []) {
                if (in_array($method, self::KEYWORDS, true) || array_key_exists($method, $locals)) {
                    continue;
                }
                $target = $this->packages[$decl['pkgKey']]['funcs'][$method] ?? null;
                if ($target !== null) {
                    $calls[] = ['method' => $method, 'to' => $target, 'receiver' => ''];
                }
                continue;
            }

            $call = $this->resolveQualified($segments, $method, $decl, $locals);
            if ($call !== null) {
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * @param string[] $segments receiver segments, left of the method name
     * @param GoDecl $decl
     * @param array<string, GoTypeRef|string|null> $locals
     * @return array{method: string, to?: string, receiver: string}|null
     */
    private function resolveQualified(array $segments, string $method, array $decl, array $locals): ?array
    {
        $receiver = implode('.', $segments);
        $unresolved = $this->isExported($method) ? ['method' => $method, 'receiver' => $receiver] : null;
        $first = $segments[0];

        if (!array_key_exists($first, $locals) && isset($decl['imports'][$first])) {
            $pkgKey = $this->packageOfImport($decl['imports'][$first]);
            if ($pkgKey === self::EXTERNAL) {
                return null;
            }
            $package = $pkgKey === null ? null : ($this->packages[$pkgKey] ?? null);
            if (count($segments) === 1 && $package !== null) {
                if (isset($package['funcs'][$method])) {
                    return ['method' => $method, 'to' => $package['funcs'][$method], 'receiver' => $receiver];
                }
                if (isset($package['types'][$method])) {
                    return null; // conversion: billing.Amount(x)
                }
            }

            return $unresolved;
        }

        $type = $locals[$first] ?? null;
        foreach (array_slice($segments, 1) as $field) {
            if (!is_array($type)) {
                break;
            }
            $declared = $this->packages[$type['pkg']]['fields'][$type['type']][$field] ?? null;
            $origin = $declared === null ? null : ($this->declCache[$declared[1]] ?? null);
            $type = $origin === null ? null : $this->resolveType($declared[0], $origin);
        }

        if ($type === self::EXTERNAL) {
            return null;
        }
        if (is_array($type)) {
            $target = $this->packages[$type['pkg']]['methods'][$type['type']][$method] ?? null;
            if ($target !== null) {
                return ['method' => $method, 'to' => $target, 'receiver' => $receiver];
            }
        }

        return $unresolved;
    }

    private function isExported(string $name): bool
    {
        return $name !== '' && ctype_upper($name[0]);
    }

    /**
     * Text of the expression that ends at the dot at $dot (balanced calls and index expressions).
     */
    private function receiverBefore(string $code, int $dot): string
    {
        $depth = 0;
        $start = $dot;
        for ($i = $dot - 1; $i >= 0; $i--) {
            $char = $code[$i];
            if ($char === ')' || $char === ']') {
                $depth++;
            } elseif ($char === '(' || $char === '[') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && !preg_match('/[\w.]/', $char)) {
                break;
            }
            $start = $i;
        }

        return trim(substr($code, $start, $dot - $start));
    }

    /**
     * The line without comments, with string and rune literals blanked. $state carries an open
     * raw string or block comment to the next line.
     *
     * @param array{raw: bool, block: bool} $state
     */
    private function codeOf(string $line, array &$state): string
    {
        $out = '';
        $length = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];
            if ($state['block']) {
                if ($char === '*' && ($line[$i + 1] ?? '') === '/') {
                    $state['block'] = false;
                    $i++;
                }
                continue;
            }
            if ($state['raw']) {
                if ($char === '`') {
                    $state['raw'] = false;
                    $out .= '`';
                }
                continue;
            }
            if ($char === '/' && ($line[$i + 1] ?? '') === '/') {
                break;
            }
            if ($char === '/' && ($line[$i + 1] ?? '') === '*') {
                $state['block'] = true;
                $i++;
                continue;
            }
            if ($char === '`') {
                $state['raw'] = true;
                $out .= '`';
                continue;
            }
            if ($char === '"' || $char === "'") {
                $out .= $char;
                for ($i++; $i < $length && $line[$i] !== $char; $i++) {
                    if ($line[$i] === '\\') {
                        $i++;
                    }
                }
                $out .= $char;
                continue;
            }
            $out .= $char;
        }

        return $out;
    }

    private function resolvedFile(string $file): string
    {
        return $this->resolvedFiles[$file] ??= str_replace('\\', '/', ($this->realpath)($file) ?: $file);
    }

    private function resolvedRoot(): string
    {
        return $this->resolvedRoot ??= str_replace('\\', '/', rtrim(($this->realpath)((string) $this->projectRoot) ?: (string) $this->projectRoot, '/\\'));
    }

    private function moduleName(string $file, string $declaredPackage): string
    {
        if ($this->projectRoot === null) {
            return $declaredPackage;
        }

        $root = $this->resolvedRoot();
        $path = $this->resolvedFile($file);

        if (!str_starts_with($path, $root . '/')) {
            return $declaredPackage;
        }

        $relativeDirectory = dirname(substr($path, strlen($root) + 1));
        if ($relativeDirectory === '.' || $relativeDirectory === '') {
            return $declaredPackage;
        }

        $segments = array_values(array_filter(explode('/', $relativeDirectory), static fn(string $segment): bool => $segment !== ''));
        $directoryPackage = basename($relativeDirectory);

        return NodeIdCodec::encodeGoModule($segments, $declaredPackage === $directoryPackage ? null : $declaredPackage);
    }
}
