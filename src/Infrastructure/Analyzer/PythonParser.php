<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeFactory;

/**
 * PythonParser
 *
 * Best-effort parser for Python source files. Detects:
 *
 * Nodes:
 *   - Top-level functions and class methods, with cyclomatic `complexity` in metadata when above 1
 *   - Framework entrypoints (Flask/FastAPI HTTP routes, Django CBV methods,
 *     Click/Typer CLI commands, Celery tasks)
 *   - A file node (`python:file:<path>`) for module-level code that calls something or runs the
 *     module as a script (`if __name__ == "__main__":`, top-level loops and calls)
 *
 * Edges:
 *   - Intra-file function calls
 *   - Cross-module calls, resolved to the node of the imported project file
 *   - Method calls: self/cls/super, constructed instances (`Repo().save()`),
 *     classes (`Repo.build()`), typed locals and attributes (`x = Repo()`)
 *   - Functions and bound methods passed as callbacks (`Thread(target=work)`, `run(self._handler)`)
 *
 * @phpstan-type PyIndex array{
 *   nodes: Node[],
 *   functions: array<string, string>,
 *   classes: array<string, array{methods: array<string, string>, parents: string[], attrs: array<string, string>}>,
 *   imports: array<string, array{module: string, name: ?string}>,
 *   signatureEnd: array<int, int>,
 *   paramTypes: array<int, array<string, string>>,
 *   paramNames: array<int, string[]>,
 *   isScript: bool
 * }
 * @phpstan-type PyMasked array{code: string[], continued: bool[]}
 * @phpstan-type PyContext array{file: string, index: PyIndex}
 */
final class PythonParser implements FileParser
{
    private const MAX_RESOLUTION_DEPTH = 5;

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

    /** @var array<string, array{stamp: string, context: PyContext}> */
    private array $contextCache = [];

    /** @var array<string, ?string> */
    private array $moduleFileCache = [];

    public function __construct(
        private readonly NodeFactory $nodeFactory,
        private readonly string $projectRoot
    ) {
    }

    /**
     * @return array{nodes: Node[], edges: Edge[]}
     */
    public function parse(string $file): array
    {
        $lines = $this->readLines($file);
        if ($lines === null) {
            return ['nodes' => [], 'edges' => []];
        }

        $masked = $this->maskSource($lines);
        $context = ['file' => $file, 'index' => $this->buildIndex($file, $lines, $masked)];
        $scan = $this->collectEdges($lines, $masked, $context);

        $nodes = [];
        foreach ($context['index']['nodes'] as $node) {
            $nodes[] = $this->withComplexity($node, $scan['complexity'][$node->id()] ?? 1);
        }
        if ($scan['fileNode'] !== null) {
            $nodes[] = $scan['fileNode'];
        }

        return ['nodes' => $nodes, 'edges' => $scan['edges']];
    }

    private function withComplexity(Node $node, int $complexity): Node
    {
        if ($complexity <= 1) {
            return $node;
        }

        return $this->nodeFactory->create(
            $node->class(),
            $node->method(),
            $node->file(),
            $node->line(),
            $node->language(),
            array_merge($node->metadata() ?? [], ['complexity' => $complexity]),
            $node->type()
        );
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
     * @param PyMasked $masked same lines without strings and comments, for scope decisions
     * @return PyIndex
     */
    private function buildIndex(string $file, array $lines, array $masked): array
    {
        $module = $this->moduleNameFromPath($file);

        $nodes = [];
        $functions = [];
        $classes = [];
        $signatureEnd = [];
        $paramTypes = [];
        $paramNames = [];
        $isScript = false;
        $topLevelCalls = [];

        $currentClass = null;
        $currentClassParents = '';
        $classIndent = null;
        $classMethodIndent = null;
        $ignoredScopeIndent = null;
        $functionScopeIndent = null;
        $pendingDecorator = null;
        $pendingPropertyAccessor = null;
        $skipUntil = -1;

        foreach ($lines as $idx => $line) {
            // Comment-only lines and string continuations must not open or close scopes.
            if ($idx <= $skipUntil || ($masked['continued'][$idx] ?? false) || trim($masked['code'][$idx] ?? '') === '') {
                continue;
            }

            $lineNo = $idx + 1;
            $indent = $this->indentOf($line);
            $trim = ltrim($line);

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
                $currentClassParents = '';
                $classIndent = null;
                $classMethodIndent = null;
            }

            // `self.repo = Repo()` types the attribute for later `self.repo.save()` calls.
            if ($currentClass !== null
                && preg_match('/\bself\.([A-Za-z_]\w*)\s*(?::\s*[\w.\[\], |]+)?=\s*([A-Za-z_][\w.]*)\s*\(/', $trim, $am)
            ) {
                $classes[$currentClass]['attrs'][$am[1]] ??= $am[2];
            }

            if (preg_match('/^class\s+([A-Za-z_][A-Za-z0-9_]*)\s*(?:\(([^)]*)\))?\s*:/', $trim, $m)) {
                $isFunctionLocal = $functionScopeIndent !== null && $indent > $functionScopeIndent;
                $isNestedClass = $currentClass !== null && $classIndent !== null && $indent > $classIndent;
                if ($isFunctionLocal || $isNestedClass) {
                    $ignoredScopeIndent = $indent;
                    $pendingDecorator = null;
                    $pendingPropertyAccessor = null;
                    continue;
                }
                $currentClass = $m[1];
                $currentClassParents = $m[2] ?? '';
                $classIndent = $indent;
                $classMethodIndent = null;
                $pendingDecorator = null;
                $pendingPropertyAccessor = null;
                $classes[$currentClass] ??= [
                    'methods' => [],
                    'parents' => $this->parentNames($currentClassParents),
                    'attrs' => [],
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
                $detected = $this->detectFrameworkDecorator($trim);
                if ($detected !== null) {
                    $pendingDecorator = $detected;
                }
                continue;
            }

            if ($indent === 0 && $this->isMainGuard($trim)) {
                $isScript = true;
                continue;
            }
            if ($indent === 0 && preg_match('/^while\b/', $trim)) {
                $isScript = true;
            }
            $maskedTrim = trim($masked['code'][$idx]);
            if ($indent === 0
                && !preg_match('/^(?:(?:async\s+)?def|class|@|import|from)\b/', $maskedTrim)
                && !$this->isAssignment($maskedTrim)
                && preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\s*\(/', $maskedTrim, $calledAtTop)
            ) {
                $topLevelCalls = array_merge($topLevelCalls, $calledAtTop[1]);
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
                    $paramNames[$idx][] = ltrim($param['name'], '*');
                    if (isset($param['type']) && preg_match('/^(?:Optional\[)?([A-Za-z_][\w.]*)/', $param['type'], $tm)) {
                        $paramTypes[$idx][$param['name']] = $tm[1];
                    }
                }
                $metadata = array_merge($metadata, $sigMeta);
                if ($metadata === []) {
                    $metadata = null;
                }

                if ($indent === 0) {
                    $node = $this->nodeFactory->create($module, $fn, $file, $lineNo, 'python', $metadata);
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

        // Same evidence as the file node: a module-level call to a function of this file.
        $isScript = $isScript || array_intersect($topLevelCalls, array_keys($functions)) !== [];

        return [
            'nodes' => $nodes,
            'functions' => $functions,
            'classes' => $classes,
            'imports' => $this->collectImportAliases($lines),
            'signatureEnd' => $signatureEnd,
            'paramTypes' => $paramTypes,
            'paramNames' => $paramNames,
            'isScript' => $isScript,
        ];
    }

    private function isMainGuard(string $trim): bool
    {
        return preg_match('/^if\s+__name__\s*==\s*[\'"]__main__[\'"]\s*:/', $trim) === 1;
    }

    /**
     * Pass 2: edges from function, method and module-level code, and decision points per node.
     *
     * @param string[] $lines
     * @param PyMasked $masked
     * @param PyContext $context
     * @return array{edges: Edge[], complexity: array<string, int>, fileNode: ?Node}
     */
    private function collectEdges(array $lines, array $masked, array $context): array
    {
        $index = $context['index'];
        $module = $this->moduleNameFromPath($context['file']);
        $relativePath = ProjectRelativePath::for($context['file'], $this->projectRoot);
        $fileNodeId = $this->nodeFactory
            ->create($relativePath, '__file', $context['file'], null, 'python', null, Node::TYPE_FILE)
            ->id();
        $edges = [];
        $complexity = [];
        $evidence = [];
        $fileHasEdges = false;

        $currentNodeId = null;
        $currentDefIndent = null;
        $currentClass = null;
        $classIndent = null;
        $classMethodIndent = null;
        $ignoredScopeIndent = null;
        $functionScopeIndent = null;
        $pendingPropertyAccessor = null;
        $localTypes = [];
        $moduleTypes = [];
        $localNames = [];
        $moduleNames = [];
        $bracketDepth = 0;
        $skipStatement = false;
        $skipUntil = -1;

        foreach ($masked['code'] as $idx => $code) {
            if ($idx <= $skipUntil) {
                continue;
            }

            $trim = trim($code);
            // Inside a string or an open bracket the line continues the previous statement.
            $isContinuation = ($masked['continued'][$idx] ?? false) || $bracketDepth > 0;
            $bracketDepth = max(0, $bracketDepth + $this->bracketDelta($trim));

            if ($trim === '' || ($isContinuation && $skipStatement)) {
                continue;
            }

            $indent = $this->indentOf($code);

            if (!$isContinuation) {
                $skipStatement = false;

                if ($ignoredScopeIndent !== null && $indent <= $ignoredScopeIndent) {
                    $ignoredScopeIndent = null;
                }
                if ($functionScopeIndent !== null && $indent <= $functionScopeIndent) {
                    $functionScopeIndent = null;
                }
                if ($ignoredScopeIndent === null && $currentDefIndent !== null && $indent <= $currentDefIndent) {
                    $currentNodeId = null;
                    $currentDefIndent = null;
                    $localTypes = [];
                    $localNames = [];
                }
                if ($currentClass !== null && $classIndent !== null && $indent <= $classIndent) {
                    $currentClass = null;
                    $classIndent = null;
                    $classMethodIndent = null;
                }
            }

            if ($ignoredScopeIndent !== null) {
                // Nested functions and classes count toward the enclosing node, as closures do in PHP.
                if ($currentNodeId !== null) {
                    $complexity[$currentNodeId] = ($complexity[$currentNodeId] ?? 1) + $this->decisionPoints($trim);
                }
                continue;
            }

            if (!$isContinuation) {
                if (str_starts_with($trim, '@')) {
                    if ($trim === '@property' || preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.getter\b/', $trim)) {
                        $pendingPropertyAccessor = 'getter';
                    } elseif (preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.(setter|deleter)\b/', $trim, $propertyMatch)) {
                        $pendingPropertyAccessor = $propertyMatch[1];
                    }
                    $skipStatement = true;
                    continue;
                }

                if (preg_match('/^(?:(?:from\s+\S+\s+)?import|global|nonlocal)\b/', $trim)) {
                    $skipStatement = true;
                    continue;
                }

                if (preg_match('/^class\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $trim, $m)) {
                    $skipStatement = true;
                    $isFunctionLocal = $functionScopeIndent !== null && $indent > $functionScopeIndent;
                    $isNestedClass = $currentClass !== null && $classIndent !== null && $indent > $classIndent;
                    if ($isFunctionLocal || $isNestedClass) {
                        $ignoredScopeIndent = $indent;
                        $pendingPropertyAccessor = null;
                        continue;
                    }
                    $currentClass = $m[1];
                    $classIndent = $indent;
                    $classMethodIndent = null;
                    $currentNodeId = null;
                    $currentDefIndent = null;
                    continue;
                }

                if (preg_match('/^(?:async\s+)?def\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $trim, $m)) {
                    $fn = $m[1];
                    // Signature continuation lines are not body: `):` sits at the def indent.
                    $skipUntil = $index['signatureEnd'][$idx] ?? $idx;
                    $bracketDepth = 0;

                    if ($currentDefIndent !== null && $indent > $currentDefIndent) {
                        $ignoredScopeIndent = $indent;
                        $pendingPropertyAccessor = null;
                        continue;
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
                    $localTypes = $index['paramTypes'][$idx] ?? [];
                    $localNames = array_fill_keys($index['paramNames'][$idx] ?? [], true);

                    if ($indent === 0) {
                        $currentNodeId = $index['functions'][$fn] ?? null;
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
            }

            $isModuleLevel = $currentDefIndent === null && $currentClass === null;
            if ($isModuleLevel) {
                $nodeId = $fileNodeId;
                $types = &$moduleTypes;
                $names = &$moduleNames;
            } elseif ($currentNodeId !== null && $currentDefIndent !== null) {
                $nodeId = $currentNodeId;
                $types = &$localTypes;
                $names = &$localNames;
            } else {
                continue;
            }

            $points = $this->decisionPoints($trim, !$isContinuation);
            if ($points > 0) {
                $complexity[$nodeId] = ($complexity[$nodeId] ?? 1) + $points;
            }

            $names += $this->boundNames($trim, !$isContinuation);
            $calls = $this->callsInLine(
                $trim,
                $isModuleLevel ? null : $currentClass,
                $context,
                $types,
                !$isContinuation,
                $names
            );
            unset($types, $names);

            foreach ($calls as $call) {
                $edges[] = new Edge($nodeId, $call['to'], $call['label'], $call['type']);
            }

            if (!$isModuleLevel) {
                continue;
            }
            $fileHasEdges = $fileHasEdges || $this->callsProjectCode($calls);
            if ($isContinuation) {
                continue;
            }

            if ($indent !== 0) {
                continue;
            }
            // Libraries build tables in `for` loops and register handlers at import; a script
            // calls its own functions (`main()`, `asyncio.run(main())`) outside an assignment.
            if ($this->isMainGuard(ltrim((string) ($lines[$idx] ?? '')))) {
                $evidence['main_guard'] = true;
            } elseif (preg_match('/^while\b/', $trim)) {
                $evidence['top_level_loop'] = true;
            } elseif (!$this->isAssignment($trim) && $this->callsOwnFunction($calls, $index)) {
                $evidence['top_level_call'] = true;
            }
        }

        // Module code that only touches libraries (`log = logging.getLogger()`) gets no node.
        if (!$fileHasEdges && $evidence === []) {
            return [
                'edges' => array_values(array_filter($edges, static fn(Edge $edge): bool => $edge->from() !== $fileNodeId)),
                'complexity' => $complexity,
                'fileNode' => null,
            ];
        }

        $metadata = $evidence !== [] ? ['entrypoint_type' => 'script', 'evidence' => array_keys($evidence)] : null;
        $fileNode = $this->nodeFactory->create(
            $relativePath,
            '__file',
            $context['file'],
            null,
            'python',
            $metadata,
            Node::TYPE_FILE
        );

        return [
            'edges' => $edges,
            'complexity' => $complexity,
            'fileNode' => $this->withComplexity($fileNode, $complexity[$fileNodeId] ?? 1),
        ];
    }

    /**
     * @param array<int, array{to: string, label: string, type: string, external?: bool}> $calls
     */
    private function callsProjectCode(array $calls): bool
    {
        foreach ($calls as $call) {
            if (!($call['external'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{to: string, label: string, type: string, external?: bool}> $calls
     * @param PyIndex $index
     */
    private function callsOwnFunction(array $calls, array $index): bool
    {
        foreach ($calls as $call) {
            if ($call['type'] === 'py_call' && in_array($call['to'], $index['functions'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Plain, subscript, attribute, annotated and augmented assignments (`a["k"] += f()`). */
    private function isAssignment(string $trim): bool
    {
        return preg_match('~^[\w.,\s\[\]"\']+?(?::[^=]*)?\s*(?:\*\*|//|>>|<<|[-+*/%&|^@])?=(?!=)~', $trim) === 1;
    }

    /**
     * Cyclomatic decision points on a masked line, counted like ComplexityAnalyzer does for PHP:
     * if/elif (statement, ternary, comprehension), for/while, except, case, and/or.
     */
    private function decisionPoints(string $trim, bool $isStatementStart = true): int
    {
        $points = preg_match_all('/\b(?:if|elif|and|or)\b/', $trim);
        // A comprehension `for` on its own continuation line is not a loop statement.
        if ($isStatementStart
            && (preg_match('/^(?:(?:async\s+)?for|while|except)\b/', $trim) || preg_match('/^case\s.*:$/', $trim))
        ) {
            $points++;
        }

        return $points;
    }

    /**
     * Names a statement binds (`x = ...`, `for a, b in ...`, `with ... as x`, `except E as x`).
     *
     * @return array<string, true>
     */
    private function boundNames(string $trim, bool $isStatementStart = true): array
    {
        $targets = [];
        if ($isStatementStart && preg_match('/^([A-Za-z_][\w,\s]*?)\s*(?::[^=]*)?(?<![=!<>])=(?!=)/', $trim, $m)) {
            $targets[] = $m[1];
        }
        // for-statement and comprehension targets, `as` names, walrus targets, lambda parameters
        foreach ([
            '/\bfor\s+([\w,\s()\[\]]+?)\s+in\b/',
            '/\bas\s+([A-Za-z_]\w*)/',
            '/([A-Za-z_]\w*)\s*:=/',
            '/\blambda\b([^:]*):/',
        ] as $pattern) {
            if (preg_match_all($pattern, $trim, $m)) {
                $targets = array_merge($targets, $m[1]);
            }
        }

        $names = [];
        foreach ($targets as $target) {
            foreach (preg_split('/[\s,()\[\]*]+|=.*$/', $target) ?: [] as $name) {
                if (preg_match('/^[A-Za-z_]\w*$/', $name)) {
                    $names[$name] = true;
                }
            }
        }

        return $names;
    }

    /**
     * Blank out string contents and prefixes (keeping f-string expressions) and drop comments, so
     * later regexes only see code. `continued` marks lines that start inside a multi-line string or
     * after a backslash line continuation.
     *
     * @param string[] $lines
     * @return PyMasked
     */
    private function maskSource(array $lines): array
    {
        $code = [];
        $continued = [];
        $quote = null;
        $isFString = false;
        $braces = 0;
        $inner = null;
        $joinNext = false;

        foreach ($lines as $idx => $line) {
            $line = (string) $line;
            $continued[$idx] = $quote !== null || $joinNext;
            $out = '';
            $length = strlen($line);

            for ($p = 0; $p < $length; $p++) {
                $char = $line[$p];

                if ($quote !== null && $braces > 0) {
                    // f-string expression: code, except the strings nested in it.
                    if ($inner !== null) {
                        if ($char === '\\') {
                            $out .= '  ';
                            $p++;
                        } elseif ($char === $inner) {
                            $out .= $char;
                            $inner = null;
                        } else {
                            $out .= ' ';
                        }
                    } elseif ($char === '"' || $char === "'") {
                        $inner = $char;
                        $out .= $char;
                    } else {
                        $braces += $char === '{' ? 1 : ($char === '}' ? -1 : 0);
                        $out .= $char;
                    }
                    continue;
                }

                if ($quote !== null) {
                    if ($char === '\\') {
                        $out .= '  ';
                        $p++;
                    } elseif (substr_compare($line, $quote, $p, strlen($quote)) === 0) {
                        $out .= $quote;
                        $p += strlen($quote) - 1;
                        $quote = null;
                    } elseif ($isFString && $char === '{' && ($line[$p + 1] ?? '') !== '{') {
                        $braces = 1;
                        $out .= $char;
                    } elseif ($isFString && $char === '{') {
                        $out .= '  ';
                        $p++;
                    } else {
                        $out .= ' ';
                    }
                    continue;
                }

                if ($char === '#') {
                    break;
                }
                if ($char === '"' || $char === "'") {
                    $quote = substr($line, $p, 3) === str_repeat($char, 3) ? str_repeat($char, 3) : $char;
                    $isFString = false;
                    // `f"x"` must not leave an identifier `f` behind.
                    if (preg_match('/(?<![\w])[rRbBuUfF]{1,2}$/', $out, $prefix)) {
                        $isFString = stripos($prefix[0], 'f') !== false;
                        $out = substr($out, 0, -strlen($prefix[0])) . str_repeat(' ', strlen($prefix[0]));
                    }
                    $out .= $quote;
                    $p += strlen($quote) - 1;
                    continue;
                }
                $out .= $char;
            }

            // A one-quote string only crosses lines after a backslash.
            if ($quote !== null && strlen($quote) === 1 && !str_ends_with($line, '\\')) {
                $quote = null;
                $braces = 0;
                $inner = null;
            }

            $joinNext = $quote === null && str_ends_with(rtrim($out), '\\');
            if ($joinNext) {
                $out = substr(rtrim($out), 0, -1);
            }

            $code[$idx] = $out;
        }

        return ['code' => $code, 'continued' => $continued];
    }

    /**
     * @param PyContext $context
     * @param array<string, string> $localTypes variable => class name, for the current function
     * @param array<string, true> $boundNames parameters and locals that shadow a function name
     * @return array<int, array{to: string, label: string, type: string, external?: bool}>
     */
    private function callsInLine(
        string $code,
        ?string $currentClass,
        array $context,
        array &$localTypes,
        bool $isStatementStart = true,
        array $boundNames = []
    ): array {
        $calls = [];
        $index = $context['index'];
        $ownClass = $currentClass !== null && isset($index['classes'][$currentClass])
            ? ['context' => $context, 'class' => $currentClass]
            : null;

        // `repo = Repo()` types the local; any other assignment to it drops the type.
        if ($isStatementStart && preg_match('/^([A-Za-z_]\w*)\s*(?::\s*[\w.\[\], |]+)?=(?!=)\s*(.*)$/', $code, $m)) {
            unset($localTypes[$m[1]]);
            if (preg_match('/^([A-Za-z_][\w.]*)\s*\(/', $m[2], $ctor) && $this->resolveClass($ctor[1], $context) !== null) {
                $localTypes[$m[1]] = $ctor[1];
            }
        }

        // Repo().save() / pkg.Repo(arg).save()
        if (preg_match_all('/(?<![\w.])([A-Za-z_][\w.]*)\s*\(([^()]*)\)\s*\.\s*([A-Za-z_]\w*)\s*\(/', $code, $ms, PREG_SET_ORDER)) {
            foreach ($ms as $m) {
                if ($m[1] === 'super') {
                    continue;
                }
                $target = $this->methodOf($this->resolveClass($m[1], $context), $m[3]);
                if ($target !== null) {
                    $calls[] = ['to' => $target, 'label' => $m[3], 'type' => 'py_method_call'];
                }
            }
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

            // self.repo.save(), with `self.repo = Repo()` somewhere in the class
            if (preg_match_all('/\bself\.([A-Za-z_]\w*)\.([A-Za-z_]\w*)\s*\(/', $code, $ms, PREG_SET_ORDER)) {
                foreach ($ms as $m) {
                    $type = $index['classes'][$currentClass]['attrs'][$m[1]] ?? null;
                    $target = $type !== null ? $this->methodOf($this->resolveClass($type, $context), $m[2]) : null;
                    if ($target !== null) {
                        $calls[] = ['to' => $target, 'label' => $m[2], 'type' => 'py_method_call'];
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

        // repo.save() (typed local), Repo.build() (class), helpers.fmt() / a.b.fmt() (imported module)
        if (preg_match_all('/(?<![\w.])((?:[A-Za-z_]\w*\.)+)([A-Za-z_]\w*)\s*\(/', $code, $ms, PREG_SET_ORDER)) {
            foreach ($ms as $m) {
                $owner = rtrim($m[1], '.');
                $name = $m[2];
                if (in_array(explode('.', $owner)[0], ['self', 'cls'], true)) {
                    continue;
                }

                $class = $this->resolveClass($localTypes[$owner] ?? $owner, $context);
                if ($class !== null) {
                    $target = $this->methodOf($class, $name);
                    if ($target !== null) {
                        $calls[] = ['to' => $target, 'label' => $name, 'type' => 'py_method_call'];
                    }
                    continue;
                }

                $imported = $this->resolveImport($owner, $context);
                if ($imported !== null && $imported['symbol'] === null) {
                    $target = $this->callableIn($imported['context'], $name);
                    if ($target !== null) {
                        $calls[] = ['to' => $target, 'label' => $name, 'type' => 'py_import_call'];
                    }
                }
            }
        }

        // helper() / Repo() / imported()
        if (preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\s*\(/', $code, $ms)) {
            foreach ($ms[1] as $called) {
                $local = $this->callableIn($context, $called);
                if ($local !== null) {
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
                    $calls[] = [
                        'to' => $import['module'] . '::' . $called,
                        'label' => $called,
                        'type' => 'py_import_call',
                        'external' => true,
                    ];
                    continue;
                }

                $target = $imported['symbol'] !== null ? $this->callableIn($imported['context'], $imported['symbol']) : null;
                if ($target !== null) {
                    $calls[] = ['to' => $target, 'label' => $called, 'type' => 'py_import_call'];
                }
            }
        }

        // run(handler) / Thread(target=work): a function passed by name is a dependency too.
        if (preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\b(?!\s*(?:[.(]|=(?!=)))/', $code, $ms)) {
            foreach (array_unique($ms[1]) as $name) {
                if (isset($boundNames[$name])) {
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
     * Node id of a function, or of a class constructor, defined in the given file.
     *
     * @param PyContext $context
     */
    private function callableIn(array $context, string $name): ?string
    {
        return $context['index']['functions'][$name]
            ?? $context['index']['classes'][$name]['methods']['__init__']
            ?? null;
    }

    /**
     * @param PyContext $context
     * @return array{context: PyContext, class: string}|null
     */
    private function resolveClass(string $name, array $context): ?array
    {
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

        $class = array_pop($parts);
        $imported = $this->resolveImport(implode('.', $parts), $context);
        if ($imported !== null && $imported['symbol'] === null
            && isset($imported['context']['index']['classes'][$class])
        ) {
            return ['context' => $imported['context'], 'class' => $class];
        }

        return null;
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

        $fromScript = $context['index']['isScript'];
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
                if ($candidate !== $this->normalizePath($fromFile) && is_file($candidate)) {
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

        $context = ['file' => $file, 'index' => $this->buildIndex($file, $lines, $this->maskSource($lines))];
        $this->contextCache[$file] = ['stamp' => $stamp, 'context' => $context];

        return $context;
    }

    /**
     * Read a parameter list that may nest brackets and span lines.
     *
     * @param string[] $lines
     * @param int $column offset of the opening parenthesis in $lines[$idx]
     * @return array{params: string, returnType: ?string, endIdx: int}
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

                        return ['params' => $params, 'returnType' => $returnType, 'endIdx' => $i];
                    }
                }

                $params .= $char;
            }

            $params .= ' ';
        }

        return ['params' => '', 'returnType' => null, 'endIdx' => $idx];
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

    /** Net change in open brackets on a masked line: string contents are already blank. */
    private function bracketDelta(string $code): int
    {
        $count = count_chars($code, 0);

        return $count[ord('(')] + $count[ord('[')] + $count[ord('{')]
            - $count[ord(')')] - $count[ord(']')] - $count[ord('}')];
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
            $part = trim($part);
            // `metaclass=ABCMeta` and generics are not parents to look methods up in.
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
     * @return array<string, mixed>|null
     */
    private function detectFrameworkDecorator(string $trim): ?array
    {
        // FastAPI / generic HTTP methods: @router.get("/path"), @app.post("/path/{id}")
        if (preg_match('/@\w+\.(get|post|put|delete|patch|head|options)\s*\(\s*["\']([^"\']+)["\']/i', $trim, $m)) {
            return [
                'entrypoint_type' => 'http',
                'http_method'     => strtoupper($m[1]),
                'http_path'       => $m[2],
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
