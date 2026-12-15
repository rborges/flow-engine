<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeFactory;
use FlowEngine\Domain\Flow\UnresolvedCall;

/**
 * PythonParser
 *
 * Best-effort parser for Python source files. Detects:
 *
 * Nodes:
 *   - Top-level functions and class methods
 *   - Framework entrypoints (Flask/FastAPI HTTP routes, Django CBV methods,
 *     Click/Typer CLI commands, Celery tasks, __main__ script entry blocks)
 *
 * Edges:
 *   - Intra-file function calls
 *   - Cross-module calls, resolved to the node of the imported project file
 *   - Method calls: self/cls/super, constructed instances (`Repo().save()`),
 *     classes (`Repo.build()`), typed locals and attributes (`x = Repo()`)
 *   - Bound methods passed as callbacks (`run(self._handler)`)
 *
 * A call `x.m()` whose receiver has no known type (unannotated parameter, call result, loop
 * variable, `getattr`) is never an edge: it is reported as an UnresolvedCall.
 *
 * @phpstan-type PyIndex array{
 *   nodes: Node[],
 *   functions: array<string, string>,
 *   classes: array<string, array{methods: array<string, string>, parents: string[], attrs: array<string, ?string>, line: int}>,
 *   imports: array<string, array{module: string, name: ?string}>,
 *   signatureEnd: array<int, int>,
 *   shadowedRoutes: array<int, string>,
 *   paramTypes: array<int, array<string, string>>,
 *   paramNames: array<int, string[]>,
 *   moduleVars: array<string, ?string>,
 *   routers: array<string, ?string>,
 *   routes: array<int, array{router: string, prefix: ?string, path: string}>,
 *   routerMounts: array<int, array{parent: string, child: string, prefix: ?string}>,
 *   mainId: ?string,
 *   scriptEntry: bool,
 *   diagnostics: array<int, array{line: int, text: string}>
 * }
 * @phpstan-type PyContext array{file: string, index: PyIndex}
 */
final class PythonParser implements FileParser, ProjectScopeAware
{
    private const MAX_RESOLUTION_DEPTH = 5;

    private const RECEIVER_MAX_LENGTH = 80;

    /** Marks a variable or attribute holding a builtin value (`[]`, `""`, `dict()`): not a project type. */
    private const BUILTIN_VALUE = '#builtin';

    /** `<file>|<class>`: a type known by where it is defined, for a file that does not import it. */
    private const TYPE_IN_FILE = '|';

    /** Builtins whose result is not a project type (a call on them is never an unresolved receiver). */
    private const BUILTIN_NAMES = [
        'str', 'int', 'float', 'bool', 'bytes', 'bytearray', 'list', 'dict', 'set', 'frozenset', 'tuple',
        'sorted', 'reversed', 'open', 'range', 'enumerate', 'zip', 'map', 'filter', 'len', 'sum', 'min',
        'max', 'abs', 'round', 'repr', 'print', 'type', 'isinstance', 'iter', 'next', 'object', 'super',
        'Exception', 'BaseException', 'ValueError', 'TypeError', 'KeyError', 'RuntimeError',
    ];

    /** Top-level standard library modules (Python 3.14 plus ones removed since 3.12). */
    private const STDLIB_MODULES = [
        'abc', 'aifc', 'annotationlib', 'antigravity', 'argparse', 'array', 'ast', 'asynchat',
        'asyncio', 'asyncore', 'atexit', 'audioop', 'base64', 'bdb', 'binascii', 'bisect', 'builtins',
        'bz2', 'cProfile', 'calendar', 'cgi', 'cgitb', 'chunk', 'cmath', 'cmd', 'code', 'codecs',
        'codeop', 'collections', 'colorsys', 'compileall', 'compression', 'concurrent', 'configparser',
        'contextlib', 'contextvars', 'copy', 'copyreg', 'crypt', 'csv', 'ctypes', 'curses',
        'dataclasses', 'datetime', 'dbm', 'decimal', 'difflib', 'dis', 'distutils', 'doctest', 'email',
        'encodings', 'ensurepip', 'enum', 'errno', 'faulthandler', 'fcntl', 'filecmp', 'fileinput',
        'fnmatch', 'fractions', 'ftplib', 'functools', 'gc', 'genericpath', 'getopt', 'getpass',
        'gettext', 'glob', 'graphlib', 'grp', 'gzip', 'hashlib', 'heapq', 'hmac', 'html', 'http',
        'idlelib', 'imaplib', 'imghdr', 'imp', 'importlib', 'inspect', 'io', 'ipaddress', 'itertools',
        'json', 'keyword', 'lib2to3', 'linecache', 'locale', 'logging', 'lzma', 'mailbox', 'mailcap',
        'marshal', 'math', 'mimetypes', 'mmap', 'modulefinder', 'msilib', 'msvcrt', 'multiprocessing',
        'netrc', 'nis', 'nntplib', 'nt', 'ntpath', 'nturl2path', 'numbers', 'opcode', 'operator',
        'optparse', 'os', 'ossaudiodev', 'pathlib', 'pdb', 'pickle', 'pickletools', 'pipes', 'pkgutil',
        'platform', 'plistlib', 'poplib', 'posix', 'posixpath', 'pprint', 'profile', 'pstats', 'pty',
        'pwd', 'py_compile', 'pyclbr', 'pydoc', 'pydoc_data', 'pyexpat', 'queue', 'quopri', 'random',
        're', 'readline', 'reprlib', 'resource', 'rlcompleter', 'runpy', 'sched', 'secrets', 'select',
        'selectors', 'shelve', 'shlex', 'shutil', 'signal', 'site', 'smtpd', 'smtplib', 'sndhdr',
        'socket', 'socketserver', 'spwd', 'sqlite3', 'sre_compile', 'sre_constants', 'sre_parse',
        'ssl', 'stat', 'statistics', 'string', 'stringprep', 'struct', 'subprocess', 'sunau',
        'symtable', 'sys', 'sysconfig', 'syslog', 'tabnanny', 'tarfile', 'telnetlib', 'tempfile',
        'termios', 'textwrap', 'this', 'threading', 'time', 'timeit', 'tkinter', 'token', 'tokenize',
        'tomllib', 'trace', 'traceback', 'tracemalloc', 'tty', 'turtle', 'turtledemo', 'types',
        'typing', 'unicodedata', 'unittest', 'urllib', 'uu', 'uuid', 'venv', 'warnings', 'wave',
        'weakref', 'webbrowser', 'winreg', 'winsound', 'wsgiref', 'xdrlib', 'xml', 'xmlrpc', 'zipapp',
        'zipfile', 'zipimport', 'zlib', 'zoneinfo',
    ];

    /** @var array<string, array{file: string, annotation: string, async: bool}> Node id => return annotation and the file it is read in */
    private array $returnTypes = [];

    /** @var array<string, array{stamp: string, context: PyContext}> */
    private array $contextCache = [];

    /** @var array<string, ?string> */
    private array $moduleFileCache = [];

    /** @var array<string, string>|null Real path => path of the analyzed files; null = anything under the root */
    private ?array $scopeFiles = null;

    /** @var array<string, array<int, array{prefix: ?string, parent: ?string, parentPrefix: ?string}>>|null Router key => where the project mounts it */
    private ?array $routerMounts = null;

    /** @var array<string, true> Real paths of the modules a Dockerfile/compose command runs as a script */
    private array $scriptEntryFiles = [];

    /** @var array<string, string[]> Real path of a script entry => Dockerfiles and compose services that run it */
    private array $scriptStarters = [];

    /**
     * @param string[] $scriptEntryFiles Python files run by a Dockerfile or compose command
     * @param array<string, string[]> $scriptStarters file => Dockerfiles and compose services that run it
     */
    public function __construct(
        private readonly NodeFactory $nodeFactory,
        private readonly string $projectRoot,
        array $scriptEntryFiles = [],
        array $scriptStarters = []
    ) {
        foreach ($scriptEntryFiles as $file) {
            $this->scriptEntryFiles[$this->pathKey($file)] = true;
        }
        foreach ($scriptStarters as $file => $origins) {
            $this->scriptStarters[$this->pathKey($file)] = $origins;
        }
    }

    /**
     * Imports are resolved only to files that are part of the analysis: an edge to a file outside
     * the scan has no node to land on, and resolving it would make the cached result of a file
     * depend on a file the cache does not fingerprint.
     */
    public function restrictToProjectFiles(array $files): void
    {
        $this->scopeFiles = [];
        foreach ($files as $file) {
            $this->scopeFiles[$this->pathKey($file)] = $file;
        }
        $this->moduleFileCache = [];
        $this->contextCache = [];
        $this->routerMounts = null;
        $this->returnTypes = [];
    }

    /**
     * `diagnostics` lists declarations (`def`/`async def`/`class`) the parser saw by
     * prefix but could not model, so a silent gap in the graph becomes a visible one.
     *
     * @return array{nodes: Node[], edges: Edge[], unresolved: UnresolvedCall[], diagnostics: array<int, array{line: int, text: string}>}
     */
    public function parse(string $file): array
    {
        $lines = $this->readLines($file);
        if ($lines === null) {
            return ['nodes' => [], 'edges' => [], 'unresolved' => [], 'diagnostics' => []];
        }

        $context = ['file' => $file, 'index' => $this->buildIndex($file, $lines)];
        $unresolved = [];

        return [
            'nodes' => [...$this->withServedPaths($context), ...$this->classNodes($context)],
            'edges' => $this->collectEdges($lines, $context, $unresolved),
            'unresolved' => $unresolved,
            'diagnostics' => $context['index']['diagnostics'],
        ];
    }

    /**
     * @return string[]|null
     */
    private function readLines(string $file): ?array
    {
        $content = @file_get_contents($file);
        if ($content === false) {
            return null;
        }

        $lines = preg_split("/\r\n|\n|\r/", $content);

        return is_array($lines) ? $lines : null;
    }

    /**
     * Pass 1: nodes plus the symbol tables that call resolution needs.
     *
     * @param string[] $lines
     * @return PyIndex
     */
    private function buildIndex(string $file, array $lines): array
    {
        $module = $this->moduleNameFromPath($file);

        $nodes = [];
        $functions = [];
        $classes = [];
        $signatureEnd = [];
        $topLevelDefs = [];
        $shadowedRoutes = [];
        $paramTypes = [];
        $paramNames = [];
        $moduleVars = [];
        $routerPrefixes = [];
        $routes = [];
        $pendingRoute = null;
        $currentParamTypes = [];

        $currentClass = null;
        $currentClassParents = '';
        $classIndent = null;
        $classMethodIndent = null;
        $ignoredScopeIndent = null;
        $functionScopeIndent = null;
        $pendingDecorator = null;
        $pendingPropertyAccessor = null;
        $skipUntil = -1;
        $diagnostics = [];
        $calledAtModuleLevel = $this->functionNamesCalledAtModuleLevel($lines);
        $startsInsideString = $this->linesStartingInsideTripleQuotes($lines);

        foreach ($lines as $idx => $line) {
            // A docstring line (`def fake():` in the text) is neither a declaration nor a scope end.
            if ($idx <= $skipUntil || isset($startsInsideString[$idx])) {
                continue;
            }

            $lineNo = $idx + 1;
            $indent = $this->indentOf($line);
            $trim = ltrim($line);
            $closesScope = !$this->isBlankOrComment($trim);

            if ($ignoredScopeIndent !== null && $closesScope && $indent <= $ignoredScopeIndent) {
                $ignoredScopeIndent = null;
            }
            if ($ignoredScopeIndent !== null) {
                continue;
            }
            if ($functionScopeIndent !== null && $closesScope && $indent <= $functionScopeIndent) {
                $functionScopeIndent = null;
            }
            if ($currentClass !== null && $classIndent !== null && $closesScope && $indent <= $classIndent) {
                $currentClass = null;
                $currentClassParents = '';
                $classIndent = null;
                $classMethodIndent = null;
            }

            $classHeader = $this->classHeader($lines, $idx);
            if ($classHeader === null && $this->isUnmodeledDeclaration($trim)) {
                $diagnostics[] = ['line' => $lineNo, 'text' => $this->diagnosticText($trim)];
            }

            // `self.repo = Repo()` types the attribute for later `self.repo.save()` calls.
            if ($currentClass !== null && !isset($startsInsideString[$idx])) {
                $this->recordAttribute($classes[$currentClass]['attrs'], $trim, $currentParamTypes);
            }

            // `repo = Repo()` at module level types the global that functions read.
            if ($indent === 0 && !isset($startsInsideString[$idx])
                && preg_match('/^([A-Za-z_]\w*)\s*(?::\s*[\w.\[\], |]+)?=(?!=)\s*(.*)$/', $trim, $mv)
            ) {
                $moduleVars[$mv[1]] = $this->valueTypeOf($mv[2]);
                unset($routerPrefixes[$mv[1]]);
                if (preg_match('/^(?:\w+\.)*APIRouter\s*\(/', $mv[2])) {
                    $arguments = $this->callArguments($this->readBracketedStatement($lines, $idx)['text'], 'APIRouter');
                    $routerPrefixes[$mv[1]] = $this->literalPrefix($arguments);
                }
            }

            if ($classHeader !== null) {
                // Bases on the next lines are not body: `):` sits at the class indent.
                $skipUntil = $classHeader['endIdx'];
                $signatureEnd[$idx] = $classHeader['endIdx'];
                $isFunctionLocal = $functionScopeIndent !== null && $indent > $functionScopeIndent;
                $isNestedClass = $currentClass !== null && $classIndent !== null && $indent > $classIndent;
                if ($isFunctionLocal || $isNestedClass) {
                    $ignoredScopeIndent = $indent;
                    $pendingDecorator = null;
                    $pendingPropertyAccessor = null;
                    continue;
                }
                $currentClass = $classHeader['name'];
                $currentClassParents = $classHeader['parents'];
                $classIndent = $indent;
                $classMethodIndent = null;
                $pendingDecorator = null;
                $pendingPropertyAccessor = null;
                $classes[$currentClass] ??= [
                    'methods' => [],
                    'parents' => $this->parentNames($currentClassParents),
                    'attrs' => [],
                    'line' => $lineNo,
                ];
                continue;
            }

            // Detect framework decorators (Flask, FastAPI, Click, Typer, Celery)
            if (preg_match('/^@/', $trim)) {
                if ($trim === '@property' || preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.getter\b/', $trim)) {
                    $pendingPropertyAccessor = 'getter';
                } elseif (preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.(setter|deleter)\b/', $trim, $propertyMatch)) {
                    $pendingPropertyAccessor = $propertyMatch[1];
                }
                $decorator = $this->readBracketedStatement($lines, $idx);
                $skipUntil = $decorator['endIdx'];
                $signatureEnd[$idx] = $decorator['endIdx'];
                $detected = $this->detectFrameworkDecorator($decorator['text'], $routerPrefixes);
                if ($detected !== null) {
                    $pendingDecorator = $detected;
                    $pendingRoute = preg_match('/^@(\w+)\.\w+\s*\(\s*["\']([^"\']*)/', $decorator['text'], $rm) && array_key_exists($rm[1], $routerPrefixes)
                        ? ['router' => $rm[1], 'prefix' => $routerPrefixes[$rm[1]], 'path' => $rm[2]]
                        : null;
                }
                continue;
            }

            // Detect __main__ script entry block
            if ($indent === 0 && preg_match('/^if\s+__name__\s*==\s*[\'"]__main__[\'"]\s*:/', $trim)) {
                $nodes[] = $this->nodeFactory->create($module, '__main__', $file, $lineNo, 'python', $this->entryBlockMetadata($file, true));
                // Synthetic entry block, not a callable function: stays out of $functions.
                continue;
            }

            if (preg_match('/^(?:async\s+)?def\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $trim, $m)) {
                $fn = $m[1];

                // The parameter list may hold calls (`p=Params()`) and span several lines.
                $signature = $this->readSignature($lines, $idx, strlen($line) - strlen($trim) + strlen($m[0]) - 1);
                $skipUntil = $signature['endIdx'];
                $signatureEnd[$idx] = $signature['endIdx'];

                // If indentation is less/equal than class indentation, we're out of the class scope.
                if ($currentClass !== null && $classIndent !== null && $indent <= $classIndent) {
                    $currentClass = null;
                    $currentClassParents = '';
                    $classIndent = null;
                    $classMethodIndent = null;
                }

                if ($currentClass !== null && $classIndent !== null && $indent > $classIndent) {
                    $classMethodIndent ??= $indent;
                    if ($indent !== $classMethodIndent) {
                        $pendingDecorator = null;
                        $pendingPropertyAccessor = null;
                        continue;
                    }
                }

                $functionScopeIndent ??= $indent;

                if (in_array($pendingPropertyAccessor, ['setter', 'deleter'], true)) {
                    $pendingDecorator = null;
                    $pendingPropertyAccessor = null;
                    continue;
                }

                $metadata = $pendingDecorator ?? [];
                if (isset($metadata['http_path']) && $pendingRoute !== null) {
                    $routes[$lineNo] = $pendingRoute;
                }
                $pendingDecorator = null;
                $pendingPropertyAccessor = null;

                // Django CBV: HTTP methods in View/ViewSet classes are implicit HTTP entrypoints.
                // Heuristic: class name contains "View"/"ViewSet" OR parents contain a View base class.
                if ($currentClass !== null && $metadata === []) {
                    $isDjangoView = str_contains($currentClass, 'View')
                        || str_contains($currentClass, 'ViewSet')
                        || preg_match('/\b\w*(?:View|ViewSet)\b/', $currentClassParents) === 1;
                    $cbvMethods = ['get', 'post', 'put', 'delete', 'patch', 'head', 'options', 'dispatch'];
                    if ($isDjangoView && in_array($fn, $cbvMethods, true)) {
                        $metadata = [
                            'entrypoint_type' => 'http',
                            'http_method'     => strtoupper($fn),
                        ];
                    }
                }

                $isMethod = ($currentClass !== null && $indent > 0);
                $sigMeta = $this->extractPythonSignature($signature['params'], $signature['returnType'], $isMethod);
                foreach ($sigMeta['params'] ?? [] as $param) {
                    $paramName = ltrim($param['name'], '*');
                    if ($paramName !== '') {
                        $paramNames[$idx][] = $paramName;
                    }
                    if (isset($param['type']) && preg_match('/^(?:Optional\[)?([A-Za-z_][\w.]*)/', $param['type'], $tm)) {
                        $paramTypes[$idx][$paramName] = $tm[1];
                    }
                }
                $currentParamTypes = $paramTypes[$idx] ?? [];
                $metadata = array_merge($metadata, $sigMeta);
                if ($metadata === []) {
                    $metadata = null;
                }

                if ($indent === 0) {
                    // `main()` at module level runs on import/execution: the function is an entrypoint.
                    if (isset($calledAtModuleLevel[$fn])) {
                        $metadata = array_merge(['entrypoint_type' => 'script'], $metadata ?? []);
                    }
                    $node = $this->nodeFactory->create($module, $fn, $file, $lineNo, 'python', $metadata);
                    // Redefining the name does not unregister the earlier route: only its node id changes.
                    $previous = $topLevelDefs[$fn] ?? null;
                    $route = $previous !== null ? $this->routeQualifier($nodes[$previous['node']]) : null;
                    if ($previous !== null && $route !== null) {
                        $qualified = $nodes[$previous['node']]->withQualifier($route);
                        // Routers of the same file may share method and path (`@users.get("/")`, `@orders.get("/")`).
                        for ($n = 2; in_array($qualified->id(), $shadowedRoutes, true); $n++) {
                            $qualified = $qualified->withQualifier($route . '#' . $n);
                        }
                        $nodes[$previous['node']] = $qualified;
                        $shadowedRoutes[$previous['idx']] = $qualified->id();
                    }
                    $topLevelDefs[$fn] = ['node' => count($nodes), 'idx' => $idx];
                    $nodes[] = $node;
                    $functions[$fn] = $node->id();
                    continue;
                }

                if ($currentClass !== null) {
                    $node = $this->nodeFactory->create($module . '.' . $currentClass, $fn, $file, $lineNo, 'python', $metadata);
                    $nodes[] = $node;
                    $classes[$currentClass]['methods'][$fn] ??= $node->id();
                    continue;
                }
            }

            // Reset pending decorator if line is neither a decorator nor a def
            if ($pendingDecorator !== null && !preg_match('/^\s*@/', $line)) {
                $pendingDecorator = null;
            }
        }

        // A module run as a script (Dockerfile CMD, compose `command:`) with top-level code but no
        // `if __name__` guard still has an entry block: give it the same `__main__` node.
        $isScriptEntry = isset($this->scriptEntryFiles[$this->pathKey($file)]);
        $mainId = null;
        $annotations = [];
        $coroutines = [];
        foreach ($nodes as $node) {
            if ($node->method() === '__main__') {
                $mainId = $node->id();
            }
            $annotations[$node->id()][] = $node->metadata()['returnType'] ?? null;
            if (preg_match('/^\s*async\s/', (string) ($lines[$node->line() - 1] ?? '')) === 1) {
                $coroutines[$node->id()] = true;
            }
        }
        foreach ($annotations as $id => $declared) {
            unset($this->returnTypes[$id]);
            // `@overload` or a second definition that disagrees: the return is not known.
            if ($declared[0] !== null && count(array_unique($declared)) === 1) {
                $this->returnTypes[$id] = ['file' => $file, 'annotation' => $declared[0], 'async' => isset($coroutines[$id])];
            }
        }
        if ($mainId === null && $isScriptEntry) {
            $codeLine = $this->firstModuleLevelCodeLine($lines);
            if ($codeLine !== null) {
                $main = $this->nodeFactory->create($module, '__main__', $file, $codeLine, 'python', $this->entryBlockMetadata($file, false));
                $nodes[] = $main;
                $mainId = $main->id();
            }
        }

        return [
            'nodes' => $nodes,
            'functions' => $functions,
            'classes' => $classes,
            'imports' => $this->collectImportAliases($lines),
            'signatureEnd' => $signatureEnd,
            'shadowedRoutes' => $shadowedRoutes,
            'paramTypes' => $paramTypes,
            'paramNames' => $paramNames,
            'moduleVars' => $moduleVars,
            'routers' => $this->localRouters($lines, $moduleVars, $routerPrefixes) + $routerPrefixes,
            'routes' => $routes,
            'routerMounts' => $this->mountStatements($lines),
            'mainId' => $mainId,
            'scriptEntry' => $isScriptEntry,
            'diagnostics' => $diagnostics,
        ];
    }

    /** `POST:/path` of an HTTP route node, null for any other node. */
    private function routeQualifier(Node $node): ?string
    {
        $metadata = $node->metadata() ?? [];

        return isset($metadata['http_method'], $metadata['http_path'])
            ? $metadata['http_method'] . ':' . $metadata['http_path']
            : null;
    }

    /**
     * Metadata of a `__main__` entry block: why it is one (`evidence`) and, when a container runs
     * the module, which Dockerfiles and compose services do (`started_by`).
     *
     * @return array{entrypoint_type: string, evidence: string[], started_by?: string[]}
     */
    private function entryBlockMetadata(string $file, bool $hasMainGuard): array
    {
        $key = $this->pathKey($file);
        $evidence = $hasMainGuard ? ['main_guard'] : [];
        if (isset($this->scriptEntryFiles[$key])) {
            $evidence[] = 'container_command';
        }

        $metadata = ['entrypoint_type' => 'script', 'evidence' => $evidence];
        if (($this->scriptStarters[$key] ?? []) !== []) {
            $metadata['started_by'] = $this->scriptStarters[$key];
        }

        return $metadata;
    }

    /**
     * Index of the last line of the import statement at `$idx` (its closing parenthesis).
     *
     * @param string[] $lines
     */
    private function importEnd(array $lines, int $idx): int
    {
        $depth = 0;
        $count = count($lines);
        for ($i = $idx; $i < $count; $i++) {
            $depth += $this->bracketDelta($this->stripComment((string) $lines[$i]));
            if ($depth <= 0) {
                return $i;
            }
        }

        return $count - 1;
    }

    private function isBlankOrComment(string $trim): bool
    {
        return $trim === '' || $trim[0] === '#';
    }

    /**
     * Records `self.x = ...` as the type of attribute x: a constructor call, an annotation, a typed
     * parameter (`self.repo = repo`) or a builtin value. A class type wins over a builtin marker.
     *
     * @param array<string, ?string> $attrs
     * @param array<string, string> $paramTypes
     */
    private function recordAttribute(array &$attrs, string $trim, array $paramTypes): void
    {
        if (!preg_match('/\bself\.([A-Za-z_]\w*)\s*(?::\s*([\w.\[\], |]+?))?\s*=(?!=)\s*(.*)$/', $trim, $am)) {
            return;
        }

        [, $name, $annotation, $rhs] = $am;
        $type = null;
        if (preg_match('/^([A-Za-z_][\w.]*)\s*\(/', $rhs, $ctor)) {
            $type = $ctor[1];
        } elseif ($annotation !== '' && preg_match('/^(?:Optional\[)?([A-Za-z_][\w.]*)/', $annotation, $tm)) {
            $type = $tm[1];
        } elseif (preg_match('/^([A-Za-z_]\w*)\s*(?:#.*)?$/', $rhs, $param) && isset($paramTypes[$param[1]])) {
            $type = $paramTypes[$param[1]];
        } elseif ($this->isBuiltinValue($rhs)) {
            $type = self::BUILTIN_VALUE;
        }

        if ($type === null) {
            return;
        }
        if (!isset($attrs[$name]) || $attrs[$name] === self::BUILTIN_VALUE) {
            $attrs[$name] = $type;
        }
    }

    /**
     * Type of the value on the right of an assignment: BUILTIN_VALUE for literals and builtin
     * constructors, the constructor name for `Name(...)`, null when it cannot be told.
     */
    private function valueTypeOf(string $rhs): ?string
    {
        $rhs = trim($rhs);
        if ($this->isBuiltinValue($rhs)) {
            return self::BUILTIN_VALUE;
        }

        return preg_match('/^([A-Za-z_][\w.]*)\s*\(/', $rhs, $ctor) === 1 ? $ctor[1] : null;
    }

    private function isBuiltinValue(string $rhs): bool
    {
        $rhs = ltrim($rhs);

        return preg_match('/^(?:[\[{"\'\d]|-\s*\d|(?:[fFrRbBuU]{1,2})["\']|(?:True|False)\b)/', $rhs) === 1
            || preg_match('/^(?:list|dict|set|frozenset|tuple|str|int|float|bool|bytes|bytearray|sorted|open|range)\s*\(/', $rhs) === 1;
    }

    /**
     * 1-based line of the first top-level statement that runs when the module is executed: a
     * compound statement (`while`, `for`, `try`...) or one that calls something. Declarations,
     * imports and plain assignments do not count.
     *
     * @param string[] $lines
     */
    private function firstModuleLevelCodeLine(array $lines): ?int
    {
        $tripleQuote = null;

        foreach ($lines as $idx => $line) {
            $startsInString = $tripleQuote !== null;
            $code = $this->codeOutsideStrings($line, $tripleQuote);

            if ($startsInString || trim($code) === '' || $this->indentOf($line) !== 0) {
                continue;
            }
            if (preg_match('/^(?:async\s+def\b|def\b|class\b|@|import\b|from\b|[)\]}]|if\s+TYPE_CHECKING\b)/', $code) === 1) {
                continue;
            }
            if (preg_match('/^(?:while|for|if|try|with|async\s+(?:for|with)|match)\b/', $code) === 1
                || preg_match('/(?<![\w.])[A-Za-z_][\w.]*\s*\(/', $code) === 1
            ) {
                return $idx + 1;
            }
        }

        return null;
    }

    /**
     * The code of one line without strings and comments; `$tripleQuote` carries the open
     * triple-quoted string (docstring) from one line to the next.
     */
    private function codeOutsideStrings(string $line, ?string &$tripleQuote): string
    {
        $code = '';
        $length = strlen($line);
        $i = 0;
        while ($i < $length) {
            if ($tripleQuote !== null) {
                $end = strpos($line, $tripleQuote, $i);
                if ($end === false) {
                    break;
                }
                $i = $end + 3;
                $tripleQuote = null;
                continue;
            }
            $char = $line[$i];
            if ($char === '#') {
                break;
            }
            if ($char === '"' || $char === "'") {
                if (substr($line, $i, 3) === str_repeat($char, 3)) {
                    $tripleQuote = str_repeat($char, 3);
                    $i += 3;
                    continue;
                }
                $i++;
                while ($i < $length && $line[$i] !== $char) {
                    $i += $line[$i] === '\\' ? 2 : 1;
                }
                $i++;
                $code .= ' ';
                continue;
            }
            $code .= $char;
            $i++;
        }

        return $code;
    }

    /**
     * Lines that begin inside a triple-quoted string (docstring body): not code, whatever they look like.
     *
     * @param string[] $lines
     * @return array<int, true>
     */
    private function linesStartingInsideTripleQuotes(array $lines): array
    {
        $inside = [];
        $tripleQuote = null;
        foreach ($lines as $idx => $line) {
            if ($tripleQuote !== null) {
                $inside[$idx] = true;
            }
            $this->codeOutsideStrings($line, $tripleQuote);
        }

        return $inside;
    }

    /**
     * Names called by statements at module level (column 0, outside `def`/`class`, strings
     * and docstrings): `main()`, `sys.exit(main())`, `asyncio.run(main())`, `x = build()`.
     *
     * @param string[] $lines
     * @return array<string, true>
     */
    private function functionNamesCalledAtModuleLevel(array $lines): array
    {
        $names = [];
        $tripleQuote = null;

        foreach ($lines as $line) {
            $startsInString = $tripleQuote !== null;
            $code = $this->codeOutsideStrings($line, $tripleQuote);

            if ($startsInString || $line === '' || $this->indentOf($line) !== 0) {
                continue;
            }
            if (preg_match('/^(?:async\s+def\b|def\b|class\b|@|import\b|from\b|[)\]}])/', $code) === 1) {
                continue;
            }
            if (preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\s*\(/', $code, $matches) > 0) {
                foreach ($matches[1] as $name) {
                    $names[$name] = true;
                }
            }
        }

        return $names;
    }

    /**
     * A line that opens a declaration by prefix (`def name`, `async def name`, `class Name`)
     * but is not in a shape buildIndex() understands, e.g. PEP 695 generics (`def f[T](x)`).
     * A class whose header classHeader() reads never gets here.
     */
    private function isUnmodeledDeclaration(string $trim): bool
    {
        if (!preg_match('/^(?:async\s+def|def|class)\s+[A-Za-z_]\w*\s*(?:[(\[:]|$)/', $trim)) {
            return false;
        }

        return !preg_match('/^(?:async\s+)?def\s+[A-Za-z_][A-Za-z0-9_]*\s*\(/', $trim);
    }

    /**
     * Header of the class declared at `$idx`, whose bases may span lines; null when the line is
     * not a class or its header has no end (`:` after the bases).
     *
     * @param string[] $lines
     * @return array{name: string, parents: string, endIdx: int}|null
     */
    private function classHeader(array $lines, int $idx): ?array
    {
        $line = (string) $lines[$idx];
        if (!preg_match('/^\s*class\s+([A-Za-z_][A-Za-z0-9_]*)\s*([(:])/', $line, $m)) {
            return null;
        }
        if ($m[2] === ':') {
            return ['name' => $m[1], 'parents' => '', 'endIdx' => $idx];
        }

        $bases = $this->readSignature($lines, $idx, strlen($m[0]) - 1);

        return preg_match('/^\s*:/', $bases['rest']) === 1
            ? ['name' => $m[1], 'parents' => $bases['params'], 'endIdx' => $bases['endIdx']]
            : null;
    }

    private function diagnosticText(string $trim): string
    {
        return strlen($trim) > 120 ? substr($trim, 0, 117) . '...' : $trim;
    }

    /**
     * Pass 2: one edge per call found inside a function, a method or the module's entry block.
     *
     * A call whose receiver has no known type is not an edge: it goes to `$unresolved`.
     *
     * @param string[] $lines
     * @param PyContext $context
     * @param UnresolvedCall[] $unresolved
     * @return Edge[]
     */
    private function collectEdges(array $lines, array $context, array &$unresolved): array
    {
        $index = $context['index'];
        $module = $this->moduleNameFromPath($context['file']);
        $mainId = $index['mainId'];
        $edges = [];

        $currentNodeId = null;
        $currentDefIndent = null;
        $currentClass = null;
        $classIndent = null;
        $classMethodIndent = null;
        $ignoredScopeIndent = null;
        $functionScopeIndent = null;
        $pendingPropertyAccessor = null;
        $moduleMode = false;
        $localTypes = [];
        $assignedType = null;
        $bracketDepth = 0;
        $skipUntil = -1;
        $startsInsideString = $this->linesStartingInsideTripleQuotes($lines);

        foreach ($lines as $idx => $line) {
            $trim = ltrim($line);
            // A comment at column 0 inside a class or function does not end it.
            if ($idx <= $skipUntil || isset($startsInsideString[$idx]) || $this->isBlankOrComment($trim)) {
                continue;
            }

            $indent = $this->indentOf($line);

            if ($ignoredScopeIndent !== null && trim($line) !== '' && $indent <= $ignoredScopeIndent) {
                $ignoredScopeIndent = null;
            }
            if ($ignoredScopeIndent !== null) {
                continue;
            }
            if ($functionScopeIndent !== null && trim($line) !== '' && $indent <= $functionScopeIndent) {
                $functionScopeIndent = null;
            }
            if ($currentClass !== null && $classIndent !== null && trim($line) !== '' && $indent <= $classIndent) {
                $currentClass = null;
                $classIndent = null;
                $classMethodIndent = null;
            }

            if (preg_match('/^@/', $trim)) {
                if ($trim === '@property' || preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.getter\b/', $trim)) {
                    $pendingPropertyAccessor = 'getter';
                } elseif (preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.(setter|deleter)\b/', $trim, $propertyMatch)) {
                    $pendingPropertyAccessor = $propertyMatch[1];
                }
                // The arguments are not body of the function above.
                $skipUntil = $index['signatureEnd'][$idx] ?? $idx;
                continue;
            }

            if (preg_match('/^class\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $trim, $m)) {
                $skipUntil = $index['signatureEnd'][$idx] ?? $idx;
                $isFunctionLocal = $functionScopeIndent !== null && $indent > $functionScopeIndent;
                $isNestedClass = $currentClass !== null && $classIndent !== null && $indent > $classIndent;
                if ($isFunctionLocal || $isNestedClass) {
                    if ($isFunctionLocal) {
                        $localTypes[$m[1]] = null;
                    }
                    $ignoredScopeIndent = $indent;
                    $pendingPropertyAccessor = null;
                    continue;
                }
                $currentClass = $m[1];
                $classIndent = $indent;
                $classMethodIndent = null;
                $currentNodeId = null;
                $currentDefIndent = null;
                $moduleMode = false;
                continue;
            }

            if (preg_match('/^(?:async\s+)?def\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $trim, $m)) {
                $fn = $m[1];
                // Signature continuation lines are not body: `):` sits at the def indent.
                $skipUntil = $index['signatureEnd'][$idx] ?? $idx;

                $nestedInBody = $currentNodeId !== null && $currentDefIndent !== null
                    && $indent > $currentDefIndent && !($moduleMode && $indent === 0);
                if ($nestedInBody) {
                    // A nested def binds its name in the enclosing function and shadows a module function of that name.
                    $localTypes[$fn] = null;
                    $ignoredScopeIndent = $indent;
                    $pendingPropertyAccessor = null;
                    continue;
                }
                $moduleMode = false;

                if ($currentClass !== null && $classIndent !== null && $indent <= $classIndent) {
                    $currentClass = null;
                    $classIndent = null;
                    $classMethodIndent = null;
                }

                if ($currentClass !== null && $classIndent !== null && $indent > $classIndent) {
                    $classMethodIndent ??= $indent;
                    if ($indent !== $classMethodIndent) {
                        $ignoredScopeIndent = $indent;
                        $pendingPropertyAccessor = null;
                        continue;
                    }
                }

                $isPropertyMutation = in_array($pendingPropertyAccessor, ['setter', 'deleter'], true);
                $pendingPropertyAccessor = null;

                $currentDefIndent = $indent;
                $functionScopeIndent ??= $indent;
                $localTypes = [];
                foreach ($index['paramNames'][$idx] ?? [] as $paramName) {
                    $localTypes[$paramName] = null;
                }
                foreach ($index['paramTypes'][$idx] ?? [] as $paramName => $paramType) {
                    $localTypes[$paramName] = $paramType;
                }
                $bracketDepth = 0;

                if ($indent === 0) {
                    $currentNodeId = $index['shadowedRoutes'][$idx] ?? $index['functions'][$fn] ?? null;
                } elseif ($currentClass !== null) {
                    $className = $module . '.' . $currentClass;
                    $tmp = $this->nodeFactory->create($className, $fn, $context['file'], ($idx + 1), 'python');
                    $currentNodeId = $tmp->id();
                } else {
                    $currentNodeId = null;
                }

                if ($isPropertyMutation && $currentClass === null) {
                    $currentNodeId = null;
                }

                continue;
            }

            // Module-level statement of a script: it runs as the entry block (`__main__`).
            if ($indent === 0 && $mainId !== null && trim($line) !== '') {
                $isGuard = preg_match('/^if\s+__name__\s*==\s*[\'"]__main__[\'"]\s*:/', $trim) === 1;
                $isImport = preg_match('/^(?:import|from)\b/', $trim) === 1;

                if ($isImport && $moduleMode) {
                    $skipUntil = $this->importEnd($lines, $idx);
                    continue;
                }
                if ($index['scriptEntry'] && !$isImport) {
                    if ($currentNodeId !== $mainId) {
                        $localTypes = [];
                        $bracketDepth = 0;
                    }
                    $currentNodeId = $mainId;
                    $currentDefIndent = -1;
                    $functionScopeIndent = 0;
                    $moduleMode = true;
                } elseif ($isGuard) {
                    $currentNodeId = $mainId;
                    $currentDefIndent = 0;
                    $functionScopeIndent = 0;
                    $moduleMode = false;
                    $localTypes = [];
                    $bracketDepth = 0;
                    continue;
                }
            }

            if ($currentNodeId === null || $currentDefIndent === null) {
                continue;
            }

            // Out of current function body.
            if ($indent <= $currentDefIndent && trim($line) !== '') {
                $currentNodeId = null;
                $currentDefIndent = null;
                continue;
            }

            // `from m import (a, b)`: the imported names are not references of the body.
            if (preg_match('/^(?:from\s+[\w.]+\s+)?import\b/', $trim) === 1) {
                $skipUntil = $this->importEnd($lines, $idx);
                continue;
            }

            $code = $this->blankStringLiterals($this->stripComment($trim));
            // Inside an open bracket, `name=value` is a keyword argument, not an assignment.
            $isStatementStart = $bracketDepth === 0;
            $bracketDepth = max(0, $bracketDepth + $this->bracketDelta($code));

            if ($isStatementStart && $assignedType !== null) {
                if ($assignedType['node'] === $currentNodeId) {
                    $localTypes[$assignedType['name']] = $assignedType['type'];
                }
                $assignedType = null;
            }

            $typesBefore = $localTypes;
            $lineUnresolved = [];
            // `user = repo.find(` goes on in the next lines: its type needs the whole statement.
            $statement = $isStatementStart && $bracketDepth > 0 && preg_match('/^[A-Za-z_]\w*\s*=(?!=)/', $code) === 1
                ? $this->blankStringLiterals($this->readBracketedStatement($lines, $idx)['text'])
                : $code;
            foreach ($this->callsInLine($code, $currentClass, $context, $localTypes, $isStatementStart, $lineUnresolved, $statement) as $call) {
                $edges[] = new Edge($currentNodeId, $call['to'], $call['label'], $call['type']);
            }
            // The next lines of `user = convert(` still see the earlier type of `user`.
            if ($isStatementStart && $bracketDepth > 0 && preg_match('/^([A-Za-z_]\w*)\s*(?::[^=]+)?=(?!=)/', $code, $am) === 1
                && array_key_exists($am[1], $typesBefore) && array_key_exists($am[1], $localTypes)
            ) {
                $assignedType = ['node' => $currentNodeId, 'name' => $am[1], 'type' => $localTypes[$am[1]]];
                $localTypes[$am[1]] = $typesBefore[$am[1]];
            }
            foreach ($lineUnresolved as $call) {
                $unresolved[] = new UnresolvedCall(
                    $currentNodeId,
                    $call['method'],
                    $context['file'],
                    $idx + 1,
                    $call['receiver'],
                    'python'
                );
            }
        }

        return $edges;
    }

    /**
     * @param PyContext $context
     * @param array<string, ?string> $localTypes variable => class name (null: bound, type unknown), for the current function
     * @param array<int, array{receiver: string, method: string}> $unresolved calls on a receiver without a known type
     * @return array<int, array{to: string, label: string, type: string}>
     */
    private function callsInLine(
        string $code,
        ?string $currentClass,
        array $context,
        array &$localTypes,
        bool $isStatementStart = true,
        array &$unresolved = [],
        ?string $statement = null
    ): array {
        $calls = [];
        $index = $context['index'];
        $ownClass = $currentClass !== null && isset($index['classes'][$currentClass])
            ? ['context' => $context, 'class' => $currentClass]
            : null;

        $typesBefore = $localTypes;
        if ($isStatementStart) {
            $returned = $this->returnedType($statement ?? $code, $currentClass, $context, $localTypes);
            $this->bindStatementTargets($code, $context, $localTypes);
            if ($returned !== null && array_key_exists($returned['name'], $localTypes) && $localTypes[$returned['name']] === null) {
                $localTypes[$returned['name']] = $returned['type'];
            }
        }
        if (preg_match_all('/([A-Za-z_]\w*)\s*:=/', $code, $walrus) > 0) {
            $localTypes = array_replace($localTypes, array_fill_keys($walrus[1], null));
        }

        // A comprehension variable shadows the name only inside this line.
        $types = $localTypes;
        // `node = node.next()`: the right side still sees the earlier type.
        if ($isStatementStart && preg_match('/^([A-Za-z_]\w*)\s*=(?!=)/', $code, $am) === 1 && array_key_exists($am[1], $typesBefore)) {
            $types[$am[1]] = $typesBefore[$am[1]];
        }
        foreach ($this->loopTargets($code) as $name) {
            $types[$name] = null;
        }

        if ($ownClass !== null) {
            // self.method() / cls.method()
            if (preg_match_all('/\b(?:self|cls)\.([A-Za-z_]\w*)\s*\(/', $code, $ms)) {
                foreach ($ms[1] as $name) {
                    $target = $this->methodOf($ownClass, $name);
                    if ($target !== null) {
                        $calls[] = ['to' => $target, 'label' => $name, 'type' => 'py_method_call'];
                    }
                }
            }

            // super().method()
            if (preg_match_all('/\bsuper\(\s*\)\.([A-Za-z_]\w*)\s*\(/', $code, $ms)) {
                foreach ($ms[1] as $name) {
                    $target = $this->inheritedMethod($ownClass, $name, 0);
                    if ($target !== null) {
                        $calls[] = ['to' => $target, 'label' => $name, 'type' => 'py_method_call'];
                    }
                }
            }

            // run(self._handler): a bound method passed around is a dependency too.
            if (preg_match_all('/\bself\.([A-Za-z_]\w*)\b(?!\s*[.(])/', $code, $ms)) {
                foreach ($ms[1] as $name) {
                    $target = $this->methodOf($ownClass, $name);
                    if ($target !== null) {
                        $calls[] = ['to' => $target, 'label' => $name, 'type' => 'py_ref'];
                    }
                }
            }
        }

        // repo.save(), Repo.build(), helpers.fmt(), Repo().save(), self.repo.save(), get().save()
        foreach ($this->receiverCalls($code) as $call) {
            $this->resolveReceiverCall($call['receiver'], $call['method'], $currentClass, $context, $types, $calls, $unresolved);
        }

        $isShadowedClass = static fn(string $name, string $target): bool => array_key_exists($name, $types)
            && str_ends_with($target, '::' . Node::CLASS_MEMBER);
        // helper() / Repo() / imported()
        if (preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\s*\(/', $code, $ms)) {
            foreach ($ms[1] as $called) {
                $local = $this->callableIn($context, $called);
                if ($local !== null) {
                    if ($isShadowedClass($called, $local)) {
                        continue;
                    }
                    $calls[] = ['to' => $local, 'label' => $called, 'type' => 'py_call'];
                    continue;
                }

                $import = $index['imports'][$called] ?? null;
                if ($import === null || isset($index['classes'][$called])) {
                    continue;
                }

                $imported = $this->resolveImport($called, $context);
                if ($imported === null) {
                    // Not a project file (stdlib, third party): keep the external dependency edge.
                    $calls[] = ['to' => $import['module'] . '::' . $called, 'label' => $called, 'type' => 'py_import_call'];
                    continue;
                }

                $target = $imported['symbol'] !== null ? $this->callableIn($imported['context'], $imported['symbol']) : null;
                if ($target !== null && !$isShadowedClass($called, $target)) {
                    $calls[] = ['to' => $target, 'label' => $called, 'type' => 'py_import_call'];
                }
            }
        }

        // run(handler) / Thread(target=work) / {"a": cleanup}: a function passed by name is a
        // dependency too, unless a parameter, local, comprehension, lambda or walrus name shadows it.
        if (preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\b(?!\s*(?:[.(]|=(?!=)))/', $code, $ms)) {
            $shadowed = $types;
            foreach ($this->lineBoundNames($code) as $name) {
                $shadowed[$name] = null;
            }
            foreach (array_unique($ms[1]) as $name) {
                if (array_key_exists($name, $shadowed)) {
                    continue;
                }
                $target = $index['functions'][$name] ?? $this->importedFunction($name, $context);
                if ($target !== null) {
                    $calls[] = ['to' => $target, 'label' => $name, 'type' => 'py_ref'];
                }
            }
        }

        return $calls;
    }

    /**
     * @return string[] names a lambda (`lambda y: y`) or an assignment expression (`z := f()`) binds in the line
     */
    private function lineBoundNames(string $code): array
    {
        $names = [];
        if (preg_match_all('/([A-Za-z_]\w*)\s*:=/', $code, $ms) > 0) {
            array_push($names, ...$ms[1]);
        }
        if (preg_match_all('/\blambda\b([^:]*):/', $code, $ms) > 0) {
            foreach ($ms[1] as $params) {
                array_push($names, ...$this->targetNames((string) preg_replace('/=[^,]*/', '', $params)));
            }
        }

        return $names;
    }

    /**
     * Node id of the project function an import alias names (`from lib.repo import cleanup`).
     *
     * @param PyContext $context
     */
    private function importedFunction(string $alias, array $context): ?string
    {
        if (!isset($context['index']['imports'][$alias])) {
            return null;
        }

        $imported = $this->resolveImport($alias, $context);
        if ($imported === null || $imported['symbol'] === null) {
            return null;
        }

        return $imported['context']['index']['functions'][$imported['symbol']] ?? null;
    }

    /**
     * Names a statement binds in the function scope. A name that is bound to something the parser
     * cannot type (loop variable, `with ... as`, tuple unpacking) loses any earlier type, such as
     * the annotation of a parameter it shadows: null means "bound here, type unknown".
     *
     * @param PyContext $context
     * @param array<string, ?string> $localTypes
     */
    private function bindStatementTargets(string $code, array $context, array &$localTypes): void
    {
        if (preg_match('/^(?:async\s+)?for\s+(.+?)\s+in\b/', $code, $fm)) {
            foreach ($this->targetNames($fm[1]) as $name) {
                $localTypes[$name] = null;
            }
        }

        if (preg_match('/^(?:async\s+)?(?:with|except)\b/', $code) && preg_match_all('/\bas\s+([A-Za-z_]\w*)/', $code, $am)) {
            foreach ($am[1] as $name) {
                $localTypes[$name] = null;
            }
        }

        if (preg_match('/^([A-Za-z_]\w*)\s*(?::\s*([\w.\[\], |]+?))?\s*=(?!=)\s*(.*)$/', $code, $m)) {
            $localTypes[$m[1]] = $this->localTypeOf($m[2], $m[3], $context);
        } elseif (preg_match('/^\(?\s*([A-Za-z_*][\w*]*(?:\s*,\s*[A-Za-z_*][\w*]*)+)\s*,?\s*\)?\s*=(?!=)/', $code, $tm)) {
            foreach ($this->targetNames($tm[1]) as $name) {
                $localTypes[$name] = null;
            }
        }

        // `first = user = other()`: every plain name of the chain is bound again.
        if (preg_match('/^(?:[A-Za-z_][\w.]*\s*=(?!=)\s*){2,}/', $code, $chain) === 1
            && preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\s*=/', $chain[0], $cm) > 0
        ) {
            $localTypes = array_replace($localTypes, array_fill_keys($cm[1], null));
        }
    }

    /**
     * Type a local gets from `name[: annotation] = value`: a project class, BUILTIN_VALUE, or null.
     *
     * @param PyContext $context
     */
    private function localTypeOf(string $annotation, string $rhs, array $context): ?string
    {
        if ($annotation !== '' && preg_match('/^(?:Optional\[)?([A-Za-z_][\w.]*)/', $annotation, $tm)) {
            if ($this->resolveClass($tm[1], $context) !== null) {
                return $tm[1];
            }
            if ($this->isExternalName($tm[1], $context)) {
                return self::BUILTIN_VALUE;
            }
        }

        $value = $this->valueTypeOf($rhs);
        if ($value === self::BUILTIN_VALUE) {
            return $value;
        }

        return $value !== null && $this->resolveClass($value, $context) !== null ? $value : null;
    }

    /**
     * The variable and type of `name = call(...)` when the callee is a project function or method
     * whose return annotation names one project class. A decorator is assumed to keep the return.
     *
     * @param PyContext $context
     * @param array<string, ?string> $types
     * @return array{name: string, type: string}|null
     */
    private function returnedType(string $statement, ?string $currentClass, array $context, array $types): ?array
    {
        if (preg_match('/^([A-Za-z_]\w*)\s*=(?!=)\s*(await\s+)?([A-Za-z_][\w.]*)\s*(\(.*\))\s*$/', $statement, $m) !== 1
            || !$this->closesAtEnd($m[4], 0)
        ) {
            return null;
        }

        $target = $this->calleeOf($m[3], $currentClass, $context, $types);
        $declared = $target !== null ? $this->returnTypes[$target] ?? null : null;
        if ($declared !== null && $declared['async'] && $m[2] === '') {
            return null;
        }
        $className = $declared !== null ? $this->classOfAnnotation($declared['annotation']) : null;
        $declaredIn = $className !== null ? $this->contextFor($declared['file']) : null;
        $class = $declaredIn !== null ? $this->resolveClass($className, $declaredIn) : null;

        // The caller may not import the class: the type carries the file that defines it.
        return $class !== null
            ? ['name' => $m[1], 'type' => $class['context']['file'] . self::TYPE_IN_FILE . $class['class']]
            : null;
    }

    /**
     * Node id of the project function or method that `name(...)` or `receiver.name(...)` calls.
     *
     * @param PyContext $context
     * @param array<string, ?string> $types
     */
    private function calleeOf(string $callee, ?string $currentClass, array $context, array $types): ?string
    {
        $dot = strrpos($callee, '.');
        if ($dot === false) {
            return array_key_exists($callee, $types)
                ? null
                : $context['index']['functions'][$callee] ?? $this->importedFunction($callee, $context);
        }

        $receiver = substr($callee, 0, $dot);
        $method = substr($callee, $dot + 1);
        if (($receiver === 'self' || $receiver === 'cls') && $currentClass !== null && isset($context['index']['classes'][$currentClass])) {
            return $this->methodOf(['context' => $context, 'class' => $currentClass], $method);
        }

        $calls = [];
        $unresolved = [];
        $this->resolveReceiverCall($receiver, $method, $currentClass, $context, $types, $calls, $unresolved);

        return $calls[0]['to'] ?? null;
    }

    /** `X`, `"X"`, `Optional[X]`, `X | None` and `Union[X, None]` give `X`; anything else gives null. */
    private function classOfAnnotation(string $annotation): ?string
    {
        $annotation = trim(str_replace(['"', "'"], '', $annotation));
        if (preg_match('/^(?:typing\.)?(?:Optional|Union)\[(.+)\]$/', $annotation, $m) === 1) {
            $annotation = str_replace(',', '|', $m[1]);
        }
        $names = array_values(array_diff(array_map('trim', explode('|', $annotation)), ['None', '']));

        return count($names) === 1 && preg_match('/^[A-Za-z_][\w.]*$/', $names[0]) === 1 ? $names[0] : null;
    }

    /**
     * @return string[] names bound by a `for` target list (`a`, `a, b`, `(a, b)`)
     */
    private function targetNames(string $targets): array
    {
        return preg_match_all('/[A-Za-z_]\w*/', $targets, $ms) > 0 ? $ms[0] : [];
    }

    /**
     * @return string[] variables of every `for x in` of the line: loops and comprehensions
     */
    private function loopTargets(string $code): array
    {
        $names = [];
        if (preg_match_all('/\bfor\s+(.+?)\s+in\b/', $code, $ms) > 0) {
            foreach ($ms[1] as $targets) {
                array_push($names, ...$this->targetNames($targets));
            }
        }

        return $names;
    }

    /**
     * Every `receiver.method(` of the line, the receiver being the whole expression to the left
     * of the dot: `repo`, `self.repo`, `pkg.Repo`, `Repo(1)`, `build().item`.
     *
     * @return array<int, array{receiver: string, method: string}>
     */
    private function receiverCalls(string $code): array
    {
        if (preg_match_all('/\.\s*([A-Za-z_]\w*)\s*\(/', $code, $ms, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $calls = [];
        foreach ($ms as $m) {
            $receiver = $this->receiverBefore($code, $m[0][1]);
            if ($receiver !== null) {
                $calls[] = ['receiver' => $receiver, 'method' => $m[1][0]];
            }
        }

        return $calls;
    }

    /**
     * The expression that ends right before the dot at `$dot`: identifiers joined by dots, with
     * balanced `(...)` and `[...]` groups in between. Literals and parenthesized expressions give null.
     */
    private function receiverBefore(string $code, int $dot): ?string
    {
        $i = $dot - 1;
        while ($i >= 0 && $code[$i] === ' ') {
            $i--;
        }
        $end = $i;
        $start = null;

        while ($i >= 0) {
            $char = $code[$i];
            if ($char === ')' || $char === ']') {
                $depth = 0;
                for (; $i >= 0; $i--) {
                    if ($code[$i] === ')' || $code[$i] === ']') {
                        $depth++;
                    } elseif ($code[$i] === '(' || $code[$i] === '[') {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                    }
                }
                if ($i < 0) {
                    return null;
                }
                $start = $i;
                $i--;
                continue;
            }

            if (ctype_alnum($char) || $char === '_') {
                while ($i >= 0 && (ctype_alnum($code[$i]) || $code[$i] === '_')) {
                    $i--;
                }
                $start = $i + 1;
                if ($i >= 0 && $code[$i] === '.') {
                    $i--;
                    continue;
                }
            }
            break;
        }

        if ($start === null) {
            return null;
        }

        $text = substr($code, $start, $end - $start + 1);

        return preg_match('/^[A-Za-z_]/', $text) === 1 ? $text : null;
    }

    /**
     * Resolve `receiver.method(` to an edge when the receiver type is known, or record it as
     * unresolved when it is not. A receiver of a known external type (stdlib, third party, builtin
     * value) is neither: the call leaves the project.
     *
     * @param PyContext $context
     * @param array<string, ?string> $types variable => class name, null when bound with unknown type
     * @param array<int, array{to: string, label: string, type: string}> $calls
     * @param array<int, array{receiver: string, method: string}> $unresolved
     */
    private function resolveReceiverCall(
        string $receiver,
        string $method,
        ?string $currentClass,
        array $context,
        array $types,
        array &$calls,
        array &$unresolved
    ): void {
        $index = $context['index'];
        preg_match('/^[A-Za-z_]\w*/', $receiver, $first);
        $first = $first[0] ?? '';
        if ($first === '' || $first === 'super') {
            return;
        }

        $edge = static fn(string $target, string $type = 'py_method_call'): array => ['to' => $target, 'label' => $method, 'type' => $type];
        $unknown = function () use ($receiver, $method, &$unresolved): void {
            $text = mb_strlen($receiver) > self::RECEIVER_MAX_LENGTH
                ? mb_substr($receiver, 0, self::RECEIVER_MAX_LENGTH - 3) . '...'
                : $receiver;
            $unresolved[] = ['receiver' => $text, 'method' => $method];
        };

        $isPlain = preg_match('/^[A-Za-z_][\w.]*$/', $receiver) === 1;
        $segments = explode('.', $receiver);

        // self.method() is resolved with the class; self.repo.save() needs the attribute type.
        if ($first === 'self' || $first === 'cls') {
            if ($receiver === $first || $currentClass === null || !isset($index['classes'][$currentClass])) {
                return;
            }
            $type = $isPlain && count($segments) === 2 ? ($index['classes'][$currentClass]['attrs'][$segments[1]] ?? null) : null;
            $this->resolveTyped($type, $method, $context, $calls, $unknown);

            return;
        }

        // Variable: a local (typed or not) or a module-level name.
        $isVariable = array_key_exists($first, $types) || array_key_exists($first, $index['moduleVars']);
        if ($isVariable && $isPlain) {
            $type = array_key_exists($first, $types) ? $types[$first] : $index['moduleVars'][$first];
            if (count($segments) === 1) {
                $this->resolveTyped($type, $method, $context, $calls, $unknown);

                return;
            }
            // repo.session.commit(): an attribute of a typed object is typed by the class.
            $class = $type !== null && $type !== self::BUILTIN_VALUE ? $this->resolveClass($type, $context) : null;
            if ($type === self::BUILTIN_VALUE || ($class === null && $type !== null && $this->isExternalName($type, $context))) {
                return;
            }
            $attrType = $class !== null && count($segments) === 2
                ? ($class['context']['index']['classes'][$class['class']]['attrs'][$segments[1]] ?? null)
                : null;
            $this->resolveTyped($attrType, $method, $class['context'] ?? $context, $calls, $unknown);

            return;
        }
        if ($isVariable) {
            // x[0].m(), x.items().m(): the result of an operation on a variable.
            $type = array_key_exists($first, $types) ? $types[$first] : $index['moduleVars'][$first];
            if ($type !== self::BUILTIN_VALUE) {
                $unknown();
            }

            return;
        }

        // Name(...).m() / pkg.Name(...).m(): the instance just constructed.
        if (!$isPlain && preg_match('/^([A-Za-z_][\w.]*)\s*\(/', $receiver, $hm) === 1
            && $this->closesAtEnd($receiver, strlen($hm[0]) - 1)
        ) {
            $class = $this->resolveClass($hm[1], $context);
            if ($class !== null) {
                $target = $this->methodOf($class, $method);
                if ($target !== null) {
                    $calls[] = $edge($target);
                }

                return;
            }
        }

        // Repo.build(), pkg.Repo.build(): a class used directly.
        if ($isPlain) {
            $class = $this->resolveClass($receiver, $context);
            if ($class !== null) {
                $target = $this->methodOf($class, $method);
                if ($target !== null) {
                    $calls[] = $edge($target);
                }

                return;
            }

            // lib.repo.cleanup() after `import lib.repo`: a function of a dotted module import.
            if (count($segments) > 1 && isset($index['imports'][$receiver])) {
                $imported = $this->resolveImport($receiver, $context);
                if ($imported !== null && $imported['symbol'] === null) {
                    $target = $this->exportedCallable($imported['context'], $method);
                    if ($target !== null) {
                        $calls[] = $edge($target, 'py_import_call');
                    }

                    return;
                }
            }

            // helpers.fmt(): a function of an imported project module.
            if (count($segments) === 1) {
                $imported = $this->resolveImport($first, $context);
                if ($imported !== null && $imported['symbol'] === null) {
                    $target = $this->exportedCallable($imported['context'], $method);
                    if ($target !== null) {
                        $calls[] = $edge($target, 'py_import_call');
                    }

                    return;
                }
                if ($imported !== null || $this->callableIn($context, $first) !== null) {
                    return;
                }
            }
        }

        if ($this->isExternalName($first, $context)) {
            return;
        }
        // `main.cache_clear()`: an attribute of a project function, not a call on an untyped object.
        if ($isPlain && count($segments) === 1 && $this->callableIn($context, $first) !== null) {
            return;
        }

        $unknown();
    }

    /**
     * A receiver whose type name is known: resolve the method, or report the receiver when the
     * type is missing or is not a class the project defines (and not an external one either).
     *
     * @param PyContext $context
     * @param array<int, array{to: string, label: string, type: string}> $calls
     */
    private function resolveTyped(?string $type, string $method, array $context, array &$calls, callable $unknown): void
    {
        if ($type === null) {
            $unknown();

            return;
        }
        if ($type === self::BUILTIN_VALUE) {
            return;
        }

        $class = $this->resolveClass($type, $context);
        if ($class === null) {
            if (!$this->isExternalName($type, $context)) {
                $unknown();
            }

            return;
        }

        $target = $this->methodOf($class, $method);
        if ($target !== null) {
            $calls[] = ['to' => $target, 'label' => $method, 'type' => 'py_method_call'];
        }
    }

    /**
     * Whether the first name of a (dotted) type or receiver comes from outside the project: a
     * builtin, or an import that does not resolve to a project file.
     *
     * @param PyContext $context
     */
    private function isExternalName(string $name, array $context): bool
    {
        $first = explode('.', $name)[0];
        if (in_array($first, self::BUILTIN_NAMES, true)) {
            return true;
        }

        return isset($context['index']['imports'][$first]) && $this->resolveImport($first, $context) === null;
    }

    /** Whether the parenthesis opened at `$open` is the last character of the text. */
    private function closesAtEnd(string $text, int $open): bool
    {
        $depth = 0;
        $length = strlen($text);
        for ($i = $open; $i < $length; $i++) {
            if ($text[$i] === '(') {
                $depth++;
            } elseif ($text[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i === $length - 1;
                }
            }
        }

        return false;
    }

    /**
     * Node id of a function, or of what constructs a class, defined in the given file.
     *
     * @param PyContext $context
     */
    private function callableIn(array $context, string $name): ?string
    {
        return $context['index']['functions'][$name]
            ?? (isset($context['index']['classes'][$name]) ? $this->constructorOf($context, $name) : null);
    }

    /**
     * Like callableIn, plus a class the module only imports (a package `__init__` re-exporting it).
     *
     * @param PyContext $module
     */
    private function exportedCallable(array $module, string $name): ?string
    {
        $target = $this->callableIn($module, $name);
        $class = $target === null ? $this->classInModule($module, $name) : null;

        return $class !== null ? $this->constructorOf($class['context'], $class['class']) : $target;
    }

    /**
     * The `__init__` of the class or of a project parent, else the node of the class itself.
     *
     * @param PyContext $context
     */
    private function constructorOf(array $context, string $class): string
    {
        return $this->methodOf(['context' => $context, 'class' => $class], '__init__') ?? $this->classNode($context, $class)->id();
    }

    /**
     * Classes no `__init__` of the project constructs (schema, dataclass, enum, exception).
     *
     * @param PyContext $context
     * @return Node[]
     */
    private function classNodes(array $context): array
    {
        $nodes = [];
        foreach (array_keys($context['index']['classes']) as $class) {
            if ($this->methodOf(['context' => $context, 'class' => $class], '__init__') === null) {
                $nodes[] = $this->classNode($context, $class);
            }
        }

        return $nodes;
    }

    /** @param PyContext $context */
    private function classNode(array $context, string $class): Node
    {
        return $this->nodeFactory->create(
            $this->moduleNameFromPath($context['file']) . '.' . $class,
            Node::CLASS_MEMBER,
            $context['file'],
            $context['index']['classes'][$class]['line'],
            'python',
            null,
            Node::TYPE_CLASS
        );
    }

    /**
     * @param PyContext $context
     * @return array{context: PyContext, class: string}|null
     */
    private function resolveClass(string $name, array $context): ?array
    {
        $separator = strrpos($name, self::TYPE_IN_FILE);
        if ($separator !== false) {
            $declaredIn = $this->contextFor(substr($name, 0, $separator));

            return $declaredIn !== null ? ['context' => $declaredIn, 'class' => substr($name, $separator + 1)] : null;
        }

        $parts = explode('.', $name);

        if (count($parts) === 1) {
            if (isset($context['index']['classes'][$name])) {
                return ['context' => $context, 'class' => $name];
            }
            $imported = $this->resolveImport($name, $context);
            if ($imported !== null && $imported['symbol'] !== null
                && isset($imported['context']['index']['classes'][$imported['symbol']])
            ) {
                return ['context' => $imported['context'], 'class' => $imported['symbol']];
            }

            return null;
        }

        // `pkg.Repo`, `pkg.sub.Repo`: the longest prefix that is an imported module, then the class
        // in it, including a class the module only re-exports (`from .repo import Repo` in __init__).
        $last = count($parts) - 1;
        $module = $this->resolveImport(implode('.', array_slice($parts, 0, $last)), $context);
        if ($module !== null && $module['symbol'] === null) {
            return $this->classInModule($module['context'], $parts[$last]);
        }

        return null;
    }

    /**
     * A class defined in the module, or imported into it (a package `__init__` re-exporting it).
     *
     * @param PyContext $module
     * @return array{context: PyContext, class: string}|null
     */
    private function classInModule(array $module, string $name, int $depth = 0): ?array
    {
        if (isset($module['index']['classes'][$name])) {
            return ['context' => $module, 'class' => $name];
        }
        if ($depth >= self::MAX_RESOLUTION_DEPTH || !isset($module['index']['imports'][$name])) {
            return null;
        }

        $imported = $this->resolveImport($name, $module, $depth + 1);

        return $imported !== null && $imported['symbol'] !== null
            && isset($imported['context']['index']['classes'][$imported['symbol']])
            ? ['context' => $imported['context'], 'class' => $imported['symbol']]
            : null;
    }

    /**
     * @param array{context: PyContext, class: string}|null $class
     */
    private function methodOf(?array $class, string $method, int $depth = 0): ?string
    {
        if ($class === null) {
            return null;
        }

        return $class['context']['index']['classes'][$class['class']]['methods'][$method]
            ?? $this->inheritedMethod($class, $method, $depth);
    }

    /**
     * @param array{context: PyContext, class: string} $class
     */
    private function inheritedMethod(array $class, string $method, int $depth): ?string
    {
        if ($depth >= self::MAX_RESOLUTION_DEPTH) {
            return null;
        }

        foreach ($class['context']['index']['classes'][$class['class']]['parents'] as $parent) {
            if ($parent === $class['class']) {
                continue;
            }
            $target = $this->methodOf($this->resolveClass($parent, $class['context']), $method, $depth + 1);
            if ($target !== null) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Follow an import alias to the project file it names.
     *
     * `symbol` is the function or class inside that file; null means the alias is the module itself.
     *
     * @param PyContext $context
     * @return array{context: PyContext, symbol: ?string}|null null when the import is not a project file
     */
    private function resolveImport(string $alias, array $context, int $depth = 0): ?array
    {
        $import = $context['index']['imports'][$alias] ?? null;
        if ($import === null || $depth >= self::MAX_RESOLUTION_DEPTH) {
            return null;
        }

        // A script's directory is sys.path[0]: only there a file can shadow a standard library module.
        $fromScript = $context['index']['mainId'] !== null;
        $moduleFile = $this->resolveModuleFile($import['module'], $context['file'], $fromScript);

        if ($import['name'] === null) {
            $target = $moduleFile !== null ? $this->contextFor($moduleFile) : null;

            return $target !== null ? ['context' => $target, 'symbol' => null] : null;
        }

        $target = $moduleFile !== null ? $this->contextFor($moduleFile) : null;
        if ($target !== null) {
            if (isset($target['index']['functions'][$import['name']]) || isset($target['index']['classes'][$import['name']])) {
                return ['context' => $target, 'symbol' => $import['name']];
            }
            // Re-export: `from .impl import Repo` inside a package __init__.
            $reexported = $this->resolveImport($import['name'], $target, $depth + 1);
            if ($reexported !== null) {
                return $reexported;
            }
        }

        // `from pkg import module`
        $separator = str_ends_with($import['module'], '.') ? '' : '.';
        $submoduleFile = $this->resolveModuleFile($import['module'] . $separator . $import['name'], $context['file'], $fromScript);
        $submodule = $submoduleFile !== null ? $this->contextFor($submoduleFile) : null;

        return $submodule !== null ? ['context' => $submodule, 'symbol' => null] : null;
    }

    /**
     * The nodes of a file with each route at the path it is served: the prefix of its router and of
     * every router or app above it. Ids are not touched: they follow the decorator.
     *
     * @param PyContext $context
     * @return Node[]
     */
    private function withServedPaths(array $context): array
    {
        $routes = $context['index']['routes'];
        if ($routes === []) {
            return $context['index']['nodes'];
        }

        return array_map(function (Node $node) use ($routes, $context): Node {
            $route = $routes[$node->line()] ?? null;
            if ($route === null || $route['prefix'] === null) {
                return $node;
            }
            $above = array_unique($this->prefixesAbove($this->routerKey($context, $route['router'])), SORT_REGULAR);
            // Served at more than one path, or under a prefix that is not a literal: only the own prefix is certain.
            $above = count($above) === 1 ? (string) reset($above) : '';
            $path = $above . $route['prefix'] . $route['path'];

            return $node->withMetadata(array_merge($node->metadata() ?? [], ['http_path' => $path !== '' ? $path : '/']));
        }, $context['index']['nodes']);
    }

    /**
     * The prefixes above a router, one per place that mounts it (null when it cannot be read).
     *
     * @param array<string, true> $seen
     * @return array<int, ?string>
     */
    private function prefixesAbove(string $router, array $seen = []): array
    {
        if (isset($seen[$router])) {
            return [null];
        }
        $seen[$router] = true;

        $prefixes = [];
        foreach ($this->routerMounts()[$router] ?? [] as $mount) {
            foreach ($mount['parent'] === null ? [''] : $this->prefixesAbove($mount['parent'], $seen) as $above) {
                $prefixes[] = $above === null || $mount['parentPrefix'] === null || $mount['prefix'] === null
                    ? null
                    : $above . $mount['parentPrefix'] . $mount['prefix'];
            }
        }

        return $prefixes === [] ? [''] : $prefixes;
    }

    /**
     * Every `include_router` of the project. An application built by a test does not serve the route.
     *
     * @return array<string, array<int, array{prefix: ?string, parent: ?string, parentPrefix: ?string}>>
     */
    private function routerMounts(): array
    {
        if ($this->routerMounts !== null) {
            return $this->routerMounts;
        }

        $this->routerMounts = [];
        foreach ($this->scopeFiles ?? [] as $file) {
            if (!str_ends_with(strtolower($file), '.py') || $this->isTestFile($file)
                || !str_contains((string) @file_get_contents($file), 'include_router')
            ) {
                continue;
            }
            $context = $this->contextFor($file);
            foreach ($context['index']['routerMounts'] ?? [] as $mount) {
                $child = $this->routerNamed($mount['child'], $context);
                if ($child === null) {
                    continue;
                }
                $parent = $this->routerNamed($mount['parent'], $context);
                $this->routerMounts[$child['key']][] = [
                    'prefix' => $mount['prefix'],
                    'parent' => $parent['key'] ?? null,
                    // Not a known router: the application, unless the code says it is a router that cannot be read.
                    'parentPrefix' => $parent !== null ? $parent['prefix'] : ($this->mayBeRouter($mount['parent'], $context) ? null : ''),
                ];
            }
        }

        return $this->routerMounts;
    }

    /**
     * The `APIRouter` a name refers to: a variable of the file, an imported one or `module.router`.
     *
     * @param PyContext $context
     * @return array{key: string, prefix: ?string}|null
     */
    private function routerNamed(string $name, array $context, int $depth = 0): ?array
    {
        if (array_key_exists($name, $context['index']['routers'])) {
            return ['key' => $this->routerKey($context, $name), 'prefix' => $context['index']['routers'][$name]];
        }
        if ($depth >= self::MAX_RESOLUTION_DEPTH) {
            return null;
        }

        $dot = strrpos($name, '.');
        if ($dot !== false) {
            $module = $this->resolveImport(substr($name, 0, $dot), $context);

            return $module !== null && $module['symbol'] === null
                ? $this->routerNamed(substr($name, $dot + 1), $module['context'], $depth + 1)
                : null;
        }

        $import = $context['index']['imports'][$name] ?? null;
        if ($import === null || $import['name'] === null) {
            return null;
        }
        $file = $this->resolveModuleFile($import['module'], $context['file'], $context['index']['mainId'] !== null);
        $module = $file !== null ? $this->contextFor($file) : null;

        return $module !== null ? $this->routerNamed($import['name'], $module, $depth + 1) : null;
    }

    /**
     * Whether a name that is not a known `APIRouter` still is a router: by its name, its annotation
     * or the function that builds it, here or in the file it is imported from.
     *
     * @param PyContext $context
     */
    private function mayBeRouter(string $name, array $context, int $depth = 0): bool
    {
        if (stripos($name, 'router') !== false) {
            return true;
        }

        $attribute = preg_match('/^(?:self|cls)\.(\w+)$/', $name, $m) === 1 ? $m[1] : null;
        $dot = strrpos($name, '.');
        if ($dot !== false && $attribute === null) {
            $module = $this->resolveImport(substr($name, 0, $dot), $context);

            return $module !== null && $depth < self::MAX_RESOLUTION_DEPTH
                && $this->mayBeRouter(substr($name, $dot + 1), $module['context'], $depth + 1);
        }

        $subject = $attribute !== null ? '(?:(?:self|cls)\.)?' . $attribute : $name;
        $annotation = '["\']?(?:[\w.]+\s*\|\s*)*(?:(?:\w+\.)*(?:Optional|Union|Annotated)\[[^\]]*)?(?:\w+\.)*APIRouter\b';
        $isRouter = '/(?<![\w.])' . $subject . '\s*(?::\s*' . $annotation . '|(?::[^=]+)?=(?!=)\s*[\w.]*router\w*\s*\()/i';
        foreach ($this->readLines($context['file']) ?? [] as $line) {
            if (preg_match($isRouter, $this->stripComment((string) $line)) === 1) {
                return true;
            }
        }

        $import = $context['index']['imports'][$name] ?? null;
        $file = $import !== null && $import['name'] !== null && $depth < self::MAX_RESOLUTION_DEPTH
            ? $this->resolveModuleFile($import['module'], $context['file'], $context['index']['mainId'] !== null)
            : null;
        $module = $file !== null ? $this->contextFor($file) : null;

        return $module !== null && $this->mayBeRouter($import['name'], $module, $depth + 1);
    }

    /** @param PyContext $context */
    private function routerKey(array $context, string $name): string
    {
        return $this->pathKey($context['file']) . '|' . $name;
    }

    private function isTestFile(string $file): bool
    {
        $relative = substr($this->normalizePath($file), strlen($this->normalizePath($this->projectRoot)));

        return preg_match('~(?:^|/)(?:tests?/|test_[^/]*$|[^/]*_test\.py$|conftest\.py$)~', str_replace('\\', '/', $relative)) === 1;
    }

    /**
     * `parent.include_router(child, prefix="/x")` statements of a file, at any indentation.
     *
     * @param string[] $lines
     * @return array<int, array{parent: string, child: string, prefix: ?string}>
     */
    private function mountStatements(array $lines): array
    {
        $mounts = [];
        $insideString = null;
        foreach ($lines as $idx => $line) {
            if (!preg_match('/^\s*([\w.]+)\.include_router\s*\(/', (string) $line, $m)) {
                continue;
            }
            $insideString ??= $this->linesStartingInsideTripleQuotes($lines);
            if (isset($insideString[$idx])) {
                continue;
            }
            $arguments = $this->callArguments($this->readBracketedStatement($lines, $idx)['text'], 'include_router');
            $child = $arguments['router'] ?? $arguments[0] ?? '';
            if (preg_match('/^[\w.]+$/', $child)) {
                $mounts[] = ['parent' => $m[1], 'child' => $child, 'prefix' => $this->literalPrefix($arguments)];
            }
        }

        return $mounts;
    }

    /**
     * Routers created inside a function (an application factory), by name. Two functions that give
     * the name different prefixes, or any other value bound to it, leave it unknown.
     *
     * @param string[] $lines
     * @param array<string, ?string> $moduleVars
     * @param array<string, ?string> $moduleRouters
     * @return array<string, ?string>
     */
    private function localRouters(array $lines, array $moduleVars, array $moduleRouters): array
    {
        $routers = [];
        $boundToOther = [];
        $insideString = null;
        foreach ($lines as $idx => $line) {
            if (!preg_match('/^\s+([A-Za-z_]\w*)\s*(?::\s*[\w.]+\s*)?=(?!=)\s*((?:\w+\.)*APIRouter\s*\()?/', (string) $line, $m)) {
                continue;
            }
            if (!isset($m[2])) {
                $boundToOther[$m[1]] = null;
                continue;
            }
            $insideString ??= $this->linesStartingInsideTripleQuotes($lines);
            if (isset($insideString[$idx])) {
                continue;
            }
            $prefix = $this->literalPrefix($this->callArguments($this->readBracketedStatement($lines, $idx)['text'], 'APIRouter'));
            $isAmbiguous = (array_key_exists($m[1], $routers) && $routers[$m[1]] !== $prefix)
                || (array_key_exists($m[1], $moduleVars) && ($moduleRouters[$m[1]] ?? null) !== $prefix);
            $routers[$m[1]] = $isAmbiguous ? null : $prefix;
        }

        return array_replace($routers, array_intersect_key($boundToOther, $routers));
    }

    /**
     * Arguments of the first call of `$name` in a statement: positional by index, the others by keyword.
     *
     * @return array<int|string, string>
     */
    private function callArguments(string $statement, string $name): array
    {
        $open = strpos($statement, '(', (int) strpos($statement, $name));
        $close = strrpos($statement, ')');
        if ($open === false || $close === false || $close < $open) {
            return [];
        }

        $arguments = [];
        foreach ($this->splitTopLevel(substr($statement, $open + 1, $close - $open - 1)) as $position => $argument) {
            $argument = trim($argument);
            if (preg_match('/^(\w+)\s*=(?!=)\s*(.*)$/s', $argument, $m)) {
                $arguments[$m[1]] = $m[2];
            } else {
                $arguments[$position] = $argument;
            }
        }

        return $arguments;
    }

    /**
     * The `prefix` argument: empty when absent, null when it is not a plain string.
     *
     * @param array<int|string, string> $arguments
     */
    private function literalPrefix(array $arguments): ?string
    {
        if (!isset($arguments['prefix'])) {
            return '';
        }

        return preg_match('/^(["\'])([^"\']*)\1$/', trim($arguments['prefix']), $m) ? $m[2] : null;
    }

    /**
     * Find the project file of a dotted module, searching from the importing file's directory up to
     * the project root (Python resolves against sys.path, which is usually one of those).
     *
     * A standard library name only resolves to a file at the root or beside a script: sys.path[0],
     * the running script's directory, is the one entry searched before the standard library.
     */
    private function resolveModuleFile(string $module, string $fromFile, bool $fromScript = false): ?string
    {
        $fromDir = dirname($this->normalizePath($fromFile));
        $key = $fromDir . '|' . $module . '|' . (int) $fromScript;
        if (array_key_exists($key, $this->moduleFileCache)) {
            return $this->moduleFileCache[$key];
        }

        $root = $this->normalizePath($this->projectRoot);
        $dots = strspn($module, '.');
        $relative = str_replace('.', DIRECTORY_SEPARATOR, substr($module, $dots));

        $bases = [];
        if ($dots > 0) {
            $base = $fromDir;
            for ($i = 1; $i < $dots; $i++) {
                $base = dirname($base);
            }
            $bases[] = $base;
        } elseif (in_array(explode('.', $module)[0], self::STDLIB_MODULES, true)) {
            $bases = array_unique($fromScript ? [$fromDir, $root] : [$root]);
        } else {
            $dir = $fromDir;
            while (true) {
                $bases[] = $dir;
                $parent = dirname($dir);
                if ($dir === $root || $parent === $dir || !str_starts_with($dir, $root . DIRECTORY_SEPARATOR)) {
                    break;
                }
                $dir = $parent;
            }
        }

        $found = null;
        foreach ($bases as $base) {
            $candidates = $relative === ''
                ? [$base . DIRECTORY_SEPARATOR . '__init__.py']
                : [
                    $base . DIRECTORY_SEPARATOR . $relative . '.py',
                    $base . DIRECTORY_SEPARATOR . $relative . DIRECTORY_SEPARATOR . '__init__.py',
                ];
            foreach ($candidates as $candidate) {
                // `celery.py` doing `from celery import Celery` means the package, not itself.
                if ($candidate !== $this->normalizePath($fromFile) && is_file($candidate) && $this->inScope($candidate)) {
                    $found = $candidate;
                    break 2;
                }
            }
        }

        return $this->moduleFileCache[$key] = $found;
    }

    /**
     * @return PyContext|null
     */
    private function contextFor(string $file): ?array
    {
        $stamp = @filemtime($file) . ':' . @filesize($file);
        if (isset($this->contextCache[$file]) && $this->contextCache[$file]['stamp'] === $stamp) {
            return $this->contextCache[$file]['context'];
        }

        $lines = $this->readLines($file);
        if ($lines === null) {
            return null;
        }

        $context = ['file' => $file, 'index' => $this->buildIndex($file, $lines)];
        $this->contextCache[$file] = ['stamp' => $stamp, 'context' => $context];

        return $context;
    }

    /**
     * The decorator or assignment at `$idx` as one line of text, up to the line that closes its brackets.
     * Without an end, only the first line.
     *
     * @param string[] $lines
     * @return array{text: string, endIdx: int}
     */
    private function readBracketedStatement(array $lines, int $idx): array
    {
        $text = '';
        $depth = 0;
        $tripleQuote = null;
        $count = count($lines);

        for ($i = $idx; $i < $count; $i++) {
            $line = (string) $lines[$i];
            $text .= $tripleQuote === null ? ltrim($this->stripComment($line)) . ' ' : '';
            $depth += $this->bracketDelta($this->codeOutsideStrings($line, $tripleQuote));
            if ($depth <= 0 && $tripleQuote === null) {
                return ['text' => $text, 'endIdx' => $i];
            }
        }

        return ['text' => ltrim((string) $lines[$idx]), 'endIdx' => $idx];
    }

    /**
     * Read a parameter list that may nest brackets and span lines.
     *
     * @param string[] $lines
     * @param int $column offset of the opening parenthesis in $lines[$idx]
     * @return array{params: string, returnType: ?string, endIdx: int, rest: string} `rest`: text after the closing parenthesis
     */
    private function readSignature(array $lines, int $idx, int $column): array
    {
        $params = '';
        $depth = 0;
        $last = min(count($lines) - 1, $idx + 80);

        for ($i = $idx; $i <= $last; $i++) {
            $text = (string) $lines[$i];
            $length = strlen($text);
            $quote = null;

            for ($p = ($i === $idx ? $column : 0); $p < $length; $p++) {
                $char = $text[$p];

                if ($quote !== null) {
                    $params .= $char;
                    if ($char === '\\' && $p + 1 < $length) {
                        $params .= $text[++$p];
                    } elseif ($char === $quote) {
                        $quote = null;
                    }
                    continue;
                }

                if ($char === '#') {
                    break;
                }
                if ($char === '"' || $char === "'") {
                    $quote = $char;
                } elseif ($char === '(' || $char === '[' || $char === '{') {
                    $depth++;
                    if ($depth === 1) {
                        continue;
                    }
                } elseif ($char === ')' || $char === ']' || $char === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $returnType = preg_match('/^\s*->\s*([^:]+?)\s*:/', substr($text, $p + 1), $rm) ? $rm[1] : null;

                        return ['params' => $params, 'returnType' => $returnType, 'endIdx' => $i, 'rest' => substr($text, $p + 1)];
                    }
                }

                $params .= $char;
            }

            $params .= ' ';
        }

        return ['params' => '', 'returnType' => null, 'endIdx' => $idx, 'rest' => ''];
    }

    /**
     * @return string[]
     */
    private function splitTopLevel(string $text): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $quote = null;
        $length = strlen($text);

        for ($p = 0; $p < $length; $p++) {
            $char = $text[$p];

            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\' && $p + 1 < $length) {
                    $current .= $text[++$p];
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[' || $char === '{') {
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

        $parts[] = $current;

        return $parts;
    }

    /** Net change in open brackets on a comment-free line, ignoring string contents. */
    private function bracketDelta(string $code): int
    {
        $delta = 0;
        $quote = null;
        $length = strlen($code);

        for ($p = 0; $p < $length; $p++) {
            $char = $code[$p];

            if ($quote !== null) {
                if ($char === '\\') {
                    $p++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(' || $char === '[' || $char === '{') {
                $delta++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $delta--;
            }
        }

        return $delta;
    }

    /**
     * Empties the content of string literals so text such as "save(" is never read as a call.
     * Expressions inside the braces of an f-string are kept, since they are real code.
     */
    private function blankStringLiterals(string $code): string
    {
        $result = '';
        $quote = null;
        $isFString = false;
        $braceDepth = 0;
        $length = strlen($code);

        for ($p = 0; $p < $length; $p++) {
            $char = $code[$p];

            if ($quote === null) {
                $result .= $char;
                if ($char === '"' || $char === "'") {
                    $quote = $char;
                    // String prefix letters right before the quote (f, rf, fr, b, u, ...).
                    preg_match('/(?<![A-Za-z0-9_])([A-Za-z]{1,2})$/', substr($code, 0, $p), $prefix);
                    $isFString = isset($prefix[1]) && stripos($prefix[1], 'f') !== false;
                    $braceDepth = 0;
                    // `f"x"` must not leave a name `f` behind.
                    if (isset($prefix[1]) && preg_match('/^[rRbBuUfF]{1,2}$/', $prefix[1]) === 1) {
                        $prefixLength = strlen($prefix[1]);
                        $result = substr($result, 0, -($prefixLength + 1)) . str_repeat(' ', $prefixLength) . $char;
                    }
                }
                continue;
            }

            if ($braceDepth > 0) {
                if ($char === '{') {
                    $braceDepth++;
                } elseif ($char === '}') {
                    $braceDepth--;
                }
                if ($char !== $quote || $braceDepth > 0) {
                    $result .= $char;
                    continue;
                }
            }

            if ($char === '\\') {
                $p++;
                continue;
            }

            if ($char === $quote) {
                $quote = null;
                $result .= $char;
                continue;
            }

            if ($isFString && $char === '{') {
                if (($code[$p + 1] ?? '') === '{') {
                    $p++;
                    continue;
                }
                $braceDepth = 1;
                $result .= $char;
            }
        }

        return $result;
    }

    private function stripComment(string $code): string
    {
        $quote = null;
        $length = strlen($code);

        for ($p = 0; $p < $length; $p++) {
            $char = $code[$p];

            if ($quote !== null) {
                if ($char === '\\') {
                    $p++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '#') {
                return substr($code, 0, $p);
            }
        }

        return $code;
    }

    /**
     * @return string[]
     */
    private function parentNames(string $rawParents): array
    {
        $names = [];
        foreach ($this->splitTopLevel($rawParents) as $part) {
            // `Base[User]` inherits from `Base`; `metaclass=ABCMeta` is not a parent to look methods up in.
            $part = (string) preg_replace('/\s*\[.*\]$/s', '', trim($part));
            if ($part !== '' && preg_match('/^[A-Za-z_][\w.]*$/', $part)) {
                $names[] = $part;
            }
        }

        return $names;
    }

    /**
     * Detect framework-specific Python decorators and return entrypoint metadata.
     *
     * Recognized frameworks:
     *   - FastAPI/Starlette: @router.get("/path"), @app.post("/path")
     *   - Flask: @app.route("/path"), @bp.route("/path", methods=["GET", "POST"])
     *   - Click: @click.command(), @click.group()
     *   - Typer / Click groups: @app.command(), @cli.command("name")
     *   - Celery: @app.task, @shared_task, @celery.task (with or without args)
     *
     * @param array<string, ?string> $routerPrefixes router variable => `prefix` of its `APIRouter(...)`
     * @return array<string, mixed>|null
     */
    private function detectFrameworkDecorator(string $trim, array $routerPrefixes): ?array
    {
        // FastAPI / generic HTTP methods: @router.get("/path"), @app.post("/path/{id}")
        if (preg_match('/@(\w+)\.(get|post|put|delete|patch|head|options)\s*\(\s*["\']([^"\']*)["\']/i', $trim, $m)) {
            return [
                'entrypoint_type' => 'http',
                'http_method'     => strtoupper($m[2]),
                // `@router.get("")` serves the router's own prefix.
                'http_path'       => $m[3] !== '' ? $m[3] : (($routerPrefixes[$m[1]] ?? '') ?: '/'),
            ];
        }

        // Flask: @app.route("/path") or @bp.route("/path", methods=["GET", "POST"])
        if (preg_match('/@\w+\.route\s*\(\s*["\']([^"\']+)["\']\s*(?:,\s*methods\s*=\s*\[([^\]]*)\])?/i', $trim, $m)) {
            $rawMethods = $m[2] ?? '';
            if ($rawMethods !== '') {
                preg_match_all('/["\']([A-Za-z]+)["\']/', $rawMethods, $mm);
                $methods = array_values(array_filter(
                    array_map('strtoupper', $mm[1] ?? []),
                    fn($s) => $s !== ''
                ));
                if ($methods === []) {
                    $methods = ['GET'];
                }
            } else {
                $methods = ['GET'];
            }
            return [
                'entrypoint_type' => 'http',
                'http_path'       => $m[1],
                'http_method'     => implode(',', $methods),
            ];
        }

        // Click: @click.command(), @click.group()
        if (preg_match('/@click\.(command|group)\b/i', $trim)) {
            return ['entrypoint_type' => 'cli', 'framework' => 'click'];
        }

        // Typer / Click group commands: @app.command(), @cli.command("name"), @app.command
        if (preg_match('/@\w+\.command\b/i', $trim)) {
            return ['entrypoint_type' => 'cli', 'framework' => 'typer'];
        }

        // Celery: @shared_task, @app.task, @celery.task (with or without parentheses/args)
        if (preg_match('/@(?:shared_task|(?:\w+)\.task)\b/i', $trim)) {
            return ['entrypoint_type' => 'async', 'framework' => 'celery'];
        }

        return null;
    }

    /**
     * Scan import lines to build an alias map.
     *
     * Supported patterns:
     *   from services.backup import BackupService
     *   from services.backup import BackupService as BS
     *   from services.backup import fn1, fn2
     *   from services.backup import (      (continued on the next lines)
     *   from . import sibling / from ..pkg.mod import name
     *   import db
     *   import os.path as osp
     *
     * @param string[] $lines
     * @return array<string, array{module: string, name: ?string}> alias => module and imported name
     *         (name is null for `import module`)
     */
    private function collectImportAliases(array $lines): array
    {
        $map = [];
        $count = count($lines);

        for ($i = 0; $i < $count; $i++) {
            $trim = ltrim((string) $lines[$i]);

            // `from module import Name [as Alias], Name2 [as Alias2], ...`
            if (preg_match('/^from\s+([\w.]+)\s+import\s+(.+)$/', $trim, $m)) {
                $modulePath = $m[1];
                $imports = $this->stripComment($m[2]);

                if (str_contains($imports, '(') && !str_contains($imports, ')')) {
                    while (++$i < $count) {
                        $continuation = $this->stripComment((string) $lines[$i]);
                        $imports .= ' ' . $continuation;
                        if (str_contains($continuation, ')')) {
                            break;
                        }
                    }
                }
                $imports = str_replace(['(', ')', '\\'], ' ', $imports);

                foreach (explode(',', $imports) as $importPart) {
                    $importPart = trim($importPart);
                    if ($importPart === '' || $importPart === '*') {
                        continue;
                    }

                    if (preg_match('/^(\w+)\s+as\s+(\w+)$/', $importPart, $im)) {
                        $map[$im[2]] = ['module' => $modulePath, 'name' => $im[1]];
                    } elseif (preg_match('/^(\w+)$/', $importPart, $im)) {
                        $map[$im[1]] = ['module' => $modulePath, 'name' => $im[1]];
                    }
                }

                continue;
            }

            // `import module [as alias]`
            if (preg_match('/^import\s+([\w.]+)(?:\s+as\s+(\w+))?/', $trim, $m)) {
                $map[$m[2] ?? $m[1]] = ['module' => $m[1], 'name' => null];
            }
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractPythonSignature(string $rawParams, ?string $returnType, bool $isMethod): array
    {
        $meta = [];
        $params = [];

        $rawParams = trim($rawParams);
        if ($rawParams !== '') {
            $parts = array_map('trim', $this->splitTopLevel($rawParams));
            foreach ($parts as $part) {
                if ($part === '') {
                    continue;
                }

                // Skip self/cls
                $nameOnly = explode(':', $part)[0];
                $nameOnly = explode('=', $nameOnly)[0];
                $nameOnly = trim($nameOnly);
                if ($isMethod && ($nameOnly === 'self' || $nameOnly === 'cls')) {
                    continue;
                }

                $p = ['name' => $nameOnly];
                if (str_contains(explode('=', $part)[0], ':')) {
                    $typeHint = trim(explode(':', $part, 2)[1]);
                    // Remove default value
                    $typeHint = trim(explode('=', $typeHint)[0]);
                    if ($typeHint !== '') {
                        $p['type'] = $typeHint;
                    }
                }
                $params[] = $p;
            }
        }

        if ($params !== []) {
            $meta['params'] = $params;
        }

        if ($returnType !== null) {
            $returnType = rtrim(trim($returnType), ':');
            if ($returnType !== '') {
                $meta['returnType'] = $returnType;
            }
        }

        return $meta;
    }

    private function indentOf(string $line): int
    {
        if (preg_match('/^(\s+)/', $line, $m)) {
            return strlen((string) $m[1]);
        }

        return 0;
    }

    private function inScope(string $file): bool
    {
        return $this->scopeFiles === null || isset($this->scopeFiles[$this->pathKey($file)]);
    }

    /** Real path when the file exists, so symlinked roots compare equal; the normalized path otherwise. */
    private function pathKey(string $path): string
    {
        $real = @realpath($path);

        return $real !== false ? $real : $this->normalizePath($path);
    }

    private function normalizePath(string $path): string
    {
        return rtrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    }

    private function moduleNameFromPath(string $file): string
    {
        $root = $this->normalizePath($this->projectRoot);
        $normalizedFile = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $file);

        $relative = $normalizedFile;
        if (str_starts_with($normalizedFile, $root . DIRECTORY_SEPARATOR)) {
            $relative = substr($normalizedFile, strlen($root . DIRECTORY_SEPARATOR));
        }

        $relative = str_replace(['\\', '/'], '/', $relative);
        $relative = preg_replace('/\.py$/', '', $relative) ?: $relative;

        // Prefer stable module names (path-like -> dotted)
        $relative = trim($relative, '/');
        if ($relative === '') {
            return 'module';
        }

        return str_replace('/', '.', $relative);
    }
}
