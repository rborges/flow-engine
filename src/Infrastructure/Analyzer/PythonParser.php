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
 * @phpstan-type PyIndex array{
 *   nodes: Node[],
 *   functions: array<string, string>,
 *   classes: array<string, array{methods: array<string, string>, parents: string[], attrs: array<string, string>}>,
 *   imports: array<string, array{module: string, name: ?string}>,
 *   signatureEnd: array<int, int>,
 *   paramTypes: array<int, array<string, string>>,
 *   diagnostics: array<int, array{line: int, text: string}>
 * }
 * @phpstan-type PyContext array{file: string, index: PyIndex}
 */
final class PythonParser implements FileParser
{
    private const MAX_RESOLUTION_DEPTH = 5;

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
     * `diagnostics` lists declarations (`def`/`async def`/`class`) the parser saw by
     * prefix but could not model, so a silent gap in the graph becomes a visible one.
     *
     * @return array{nodes: Node[], edges: Edge[], diagnostics: array<int, array{line: int, text: string}>}
     */
    public function parse(string $file): array
    {
        $lines = $this->readLines($file);
        if ($lines === null) {
            return ['nodes' => [], 'edges' => [], 'diagnostics' => []];
        }

        $context = ['file' => $file, 'index' => $this->buildIndex($file, $lines)];

        return [
            'nodes' => $context['index']['nodes'],
            'edges' => $this->collectEdges($lines, $context),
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
        $paramTypes = [];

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
            if ($idx <= $skipUntil) {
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

            if (!isset($startsInsideString[$idx]) && $this->isUnmodeledDeclaration($trim)) {
                $diagnostics[] = ['line' => $lineNo, 'text' => $this->diagnosticText($trim)];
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

            // Detect __main__ script entry block
            if ($indent === 0 && preg_match('/^if\s+__name__\s*==\s*[\'"]__main__[\'"]\s*:/', $trim)) {
                $nodes[] = $this->nodeFactory->create($module, '__main__', $file, $lineNo, 'python', [
                    'entrypoint_type' => 'script',
                ]);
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
                    if (isset($param['type']) && preg_match('/^(?:Optional\[)?([A-Za-z_][\w.]*)/', $param['type'], $tm)) {
                        $paramTypes[$idx][$param['name']] = $tm[1];
                    }
                }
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

        return [
            'nodes' => $nodes,
            'functions' => $functions,
            'classes' => $classes,
            'imports' => $this->collectImportAliases($lines),
            'signatureEnd' => $signatureEnd,
            'paramTypes' => $paramTypes,
            'diagnostics' => $diagnostics,
        ];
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
     * but is not in a shape buildIndex() understands, e.g. PEP 695 generics
     * (`def f[T](x)`) or a class header split across lines (`class A(` ... `):`).
     */
    private function isUnmodeledDeclaration(string $trim): bool
    {
        if (!preg_match('/^(?:async\s+def|def|class)\s+[A-Za-z_]\w*\s*(?:[(\[:]|$)/', $trim)) {
            return false;
        }

        return !preg_match('/^(?:async\s+)?def\s+[A-Za-z_][A-Za-z0-9_]*\s*\(/', $trim)
            && !preg_match('/^class\s+[A-Za-z_][A-Za-z0-9_]*\s*(?:\([^)]*\))?\s*:/', $trim);
    }

    private function diagnosticText(string $trim): string
    {
        return strlen($trim) > 120 ? substr($trim, 0, 117) . '...' : $trim;
    }

    /**
     * Pass 2: one edge per call found inside a function or method body.
     *
     * @param string[] $lines
     * @param PyContext $context
     * @return Edge[]
     */
    private function collectEdges(array $lines, array $context): array
    {
        $index = $context['index'];
        $module = $this->moduleNameFromPath($context['file']);
        $edges = [];

        $currentNodeId = null;
        $currentDefIndent = null;
        $currentClass = null;
        $classIndent = null;
        $classMethodIndent = null;
        $ignoredScopeIndent = null;
        $functionScopeIndent = null;
        $pendingPropertyAccessor = null;
        $localTypes = [];
        $bracketDepth = 0;
        $skipUntil = -1;

        foreach ($lines as $idx => $line) {
            if ($idx <= $skipUntil) {
                continue;
            }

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
                $classIndent = null;
                $classMethodIndent = null;
            }

            if (preg_match('/^@/', $trim)) {
                if ($trim === '@property' || preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.getter\b/', $trim)) {
                    $pendingPropertyAccessor = 'getter';
                } elseif (preg_match('/^@[A-Za-z_][A-Za-z0-9_]*\.(setter|deleter)\b/', $trim, $propertyMatch)) {
                    $pendingPropertyAccessor = $propertyMatch[1];
                }
                continue;
            }

            if (preg_match('/^class\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $trim, $m)) {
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

                if ($currentNodeId !== null && $currentDefIndent !== null && $indent > $currentDefIndent) {
                    $ignoredScopeIndent = $indent;
                    $pendingPropertyAccessor = null;
                    continue;
                }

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
                $localTypes = $index['paramTypes'][$idx] ?? [];
                $bracketDepth = 0;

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

            if ($currentNodeId === null || $currentDefIndent === null) {
                continue;
            }

            // Out of current function body.
            if ($indent <= $currentDefIndent && trim($line) !== '') {
                $currentNodeId = null;
                $currentDefIndent = null;
                continue;
            }

            $code = $this->blankStringLiterals($this->stripComment($trim));
            // Inside an open bracket, `name=value` is a keyword argument, not an assignment.
            $isStatementStart = $bracketDepth === 0;
            $bracketDepth = max(0, $bracketDepth + $this->bracketDelta($code));

            foreach ($this->callsInLine($code, $currentClass, $context, $localTypes, $isStatementStart) as $call) {
                $edges[] = new Edge($currentNodeId, $call['to'], $call['label'], $call['type']);
            }
        }

        return $edges;
    }

    /**
     * @param PyContext $context
     * @param array<string, string> $localTypes variable => class name, for the current function
     * @return array<int, array{to: string, label: string, type: string}>
     */
    private function callsInLine(
        string $code,
        ?string $currentClass,
        array $context,
        array &$localTypes,
        bool $isStatementStart = true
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

        // repo.save() (typed local), Repo.build() (class), helpers.fmt() (imported module)
        if (preg_match_all('/(?<![\w.])([A-Za-z_]\w*)\.([A-Za-z_]\w*)\s*\(/', $code, $ms, PREG_SET_ORDER)) {
            foreach ($ms as $m) {
                [, $owner, $name] = $m;
                if (in_array($owner, ['self', 'cls'], true)) {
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
                    $calls[] = ['to' => $import['module'] . '::' . $called, 'label' => $called, 'type' => 'py_import_call'];
                    continue;
                }

                $target = $imported['symbol'] !== null ? $this->callableIn($imported['context'], $imported['symbol']) : null;
                if ($target !== null) {
                    $calls[] = ['to' => $target, 'label' => $called, 'type' => 'py_import_call'];
                }
            }
        }

        return $calls;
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

        if (count($parts) === 2) {
            $imported = $this->resolveImport($parts[0], $context);
            if ($imported !== null && $imported['symbol'] === null
                && isset($imported['context']['index']['classes'][$parts[1]])
            ) {
                return ['context' => $imported['context'], 'class' => $parts[1]];
            }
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

        $moduleFile = $this->resolveModuleFile($import['module'], $context['file']);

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
        $submoduleFile = $this->resolveModuleFile($import['module'] . $separator . $import['name'], $context['file']);
        $submodule = $submoduleFile !== null ? $this->contextFor($submoduleFile) : null;

        return $submodule !== null ? ['context' => $submodule, 'symbol' => null] : null;
    }

    /**
     * Find the project file of a dotted module, searching from the importing file's directory up to
     * the project root (Python resolves against sys.path, which is usually one of those).
     */
    private function resolveModuleFile(string $module, string $fromFile): ?string
    {
        $fromDir = dirname($this->normalizePath($fromFile));
        $key = $fromDir . '|' . $module;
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

        $context = ['file' => $file, 'index' => $this->buildIndex($file, $lines)];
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
