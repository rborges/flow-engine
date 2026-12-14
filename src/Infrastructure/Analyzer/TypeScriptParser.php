<?php

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\SymbolDTO;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeFactory;
use FlowEngine\Domain\Flow\NodeIdCodec;
use FlowEngine\Domain\Flow\UnresolvedCall;

/**
 * TypeScriptParser (prototype)
 *
 * Minimal, best-effort parser for TypeScript/JavaScript files:
 * - Collects classes, methods, and exported functions
 * - Detects NestJS-style decorators (@Controller, @Get, @Post, etc.)
 * - Detects fetch/axios HTTP calls as cross-language edges
 *
 * Language tag: 'typescript' for .ts/.tsx, 'javascript' for .js/.jsx
 */
final class TypeScriptParser implements FileParser
{
    private const NAMESPACE_PATTERN = '/^(?:(?:(?:export|declare)\s+)*(?:namespace|module)\s+(?<name>[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*|["\'][^"\']+["\'])|declare\s+(?<global>global))\s*(?<open>\{)?\s*(?<trivia>(?:\/\/.*|\/\*.*)?)$/';

    /** `class X`, `abstract class X`, `export [default] [abstract] class X`; `class extends Base` has no name. */
    private const CLASS_DECLARATION = '/^(?:export\s+(?:default\s+)?)?(?:abstract\s+)?class\s+(?!(?:extends|implements)\b)([A-Za-z_$][\w$]*)/';

    /** Bytes of preceding code that the per-character heuristics may inspect. */
    private const LOOKBEHIND_BYTES = 4096;

    private bool $jsxSyntax = false;

    public function __construct(
        private readonly NodeFactory $nodeFactory,
        private readonly string $projectRoot,
        private readonly string $language = 'typescript'
    ) {
    }

    /**
     * `diagnostics` lists declarations (`function`/`class`, exported or not) seen by prefix at
     * module or namespace level that did not become a node, so the gap is visible.
     *
     * `unresolved` lists the method calls whose receiver has no declared type (never an edge).
     *
     * @return array{nodes: Node[], edges: Edge[], symbols: array<int, mixed>, diagnostics: array<int, array{line: int, text: string}>, unresolved: UnresolvedCall[]}
     */
    public function parse(string $file): array
    {
        $this->jsxSyntax = in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jsx', 'tsx'], true);
        $content = @file_get_contents($file);
        if ($content === false) {
            return ['nodes' => [], 'edges' => [], 'symbols' => [], 'diagnostics' => [], 'unresolved' => []];
        }

        $lines = preg_split("/\r\n|\n|\r/", $content);
        if (!is_array($lines)) {
            return ['nodes' => [], 'edges' => [], 'symbols' => [], 'diagnostics' => [], 'unresolved' => []];
        }

        $module = $this->moduleNameFromPath($file);

        $nodes = [];
        $edges = [];
        $diagnostics = [];

        /** @var array<string, string> functionName => nodeId */
        $topLevel = [];

        $currentClass     = null;
        $classDepth       = null;
        $depth            = 0;
        $classDeclarationDepths = [0];
        $suppressedClassDepth = null;
        /** @var array<int, array{name: string, depth: int}> */
        $namespaceStack = [];
        /** @var string[]|null */
        $pendingNamespaceNames = null;
        $pendingNamespaceBlockComment = false;
        $lexicalState = $this->newLexicalState();

        /** @var array<array{type: string, value: string}> */
        $pendingDecorators = [];

        /** @var array<array{type: string, value: string}> */
        $classDecorators = [];

        /** @var array<int, array{startDepth: int, endLine: int|null, bodyOpened: bool, expressionBody: bool, expressionNesting: int, arrowLine: int|null}> */
        $nodeTracking = [];

        /** @var array<int, string> line number => structural code, for the type scans after pass 1 */
        $structuralByLine = [];
        /** @var array<string, array<string, string>> qualified class => method => node id */
        $classMembers = [];
        /** @var array<string, string[]> qualified class => structural lines at member level */
        $classMemberLines = [];
        /** @var array<string, array<string, true>> short class name => qualified names */
        $classShortNames = [];
        /** @var array<string, int> qualified class => line of its declaration (for the heritage clause) */
        $classDeclarationLines = [];

        $arrowDeclarationStarts = $this->arrowDeclarationStarts($lines);

        // Pre-pass: every import binding (local name => origin), to resolve imported calls and receiver types.
        $bindings = $this->parseImports($lines, $file, $arrowDeclarationStarts);

        // Pre-pass: `export { X } from` / `export * from` (barrel files), for CrossLanguageEdgeDetector to follow.
        array_push($edges, ...$this->parseReExports($lines, $file, $module, $arrowDeclarationStarts));

        // Pre-pass: collect all symbols (imports including npm, exports, top-level identifiers).
        $symbols = $this->collectSymbols($lines, $file, $arrowDeclarationStarts);

        // Pass 1: collect nodes.
        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $trim   = trim($line);

            if ($pendingNamespaceNames === null && $pendingNamespaceBlockComment) {
                $namespaceToken = $this->stripNamespaceTrivia($trim, $pendingNamespaceBlockComment);
                if ($namespaceToken === null) {
                    continue;
                }
                $line = $namespaceToken;
                $trim = trim($line);
            }

            $openedPendingNamespaceNames = null;
            if ($pendingNamespaceNames !== null) {
                $namespaceToken = $this->stripNamespaceTrivia($trim, $pendingNamespaceBlockComment);
                if ($namespaceToken === null) {
                    continue;
                }
                if ($this->isNamespaceBlockOpenToken($namespaceToken, $pendingNamespaceBlockComment)) {
                    $openedPendingNamespaceNames = $pendingNamespaceNames;
                    $pendingNamespaceNames = null;
                    $line = '{';
                    $trim = '{';
                } else {
                    $pendingNamespaceNames = null;
                    $pendingNamespaceBlockComment = false;
                }
            }

            if (preg_match(self::NAMESPACE_PATTERN, $trim, $namespaceLineMatch)
                && ($namespaceLineMatch['open'] ?? '') === '{'
                && ($namespaceLineMatch['trivia'] ?? '') !== ''
            ) {
                $namespaceLineComment = $namespaceLineMatch['trivia'];
                $namespaceSuffix = $this->stripNamespaceTrivia(
                    $namespaceLineComment,
                    $pendingNamespaceBlockComment
                );
                $line = substr($line, 0, (int) strpos($line, $namespaceLineComment))
                    . ($namespaceSuffix ?? '');
                $trim = trim($line);
            }

            // Track brace depth (capture pre-update value for endLine tracking)
            $depthBefore = $depth;
            $structuralLine = $this->structuralCode(
                $line,
                $lexicalState,
                isset($arrowDeclarationStarts[$lineNo]),
            );
            $structuralLine = $this->withTemplateMarker($structuralLine, $lexicalState);
            $structuralByLine[$lineNo] = $structuralLine;
            $templateOpen = $lexicalState['templateStack'] !== [];
            $depth += substr_count($structuralLine, '{') - substr_count($structuralLine, '}');
            $classDeclarationDepths = array_values(array_filter(
                $classDeclarationDepths,
                static fn(int $allowedDepth): bool => $allowedDepth <= $depth
            ));
            if ($suppressedClassDepth !== null && $depth <= $suppressedClassDepth) {
                $suppressedClassDepth = null;
            }
            while ($namespaceStack !== [] && $depth < $namespaceStack[array_key_last($namespaceStack)]['depth']) {
                array_pop($namespaceStack);
            }

            if ($openedPendingNamespaceNames !== null) {
                $classDeclarationDepths[] = $depth;
                foreach ($openedPendingNamespaceNames as $namespaceName) {
                    $namespaceStack[] = ['name' => $namespaceName, 'depth' => $depth];
                }
                continue;
            }

            if (trim($structuralLine) === '') {
                continue;
            }

            if ($suppressedClassDepth !== null) {
                continue;
            }

            // Exit class scope when depth falls back to class entry depth
            if ($currentClass !== null && $classDepth !== null && $depth <= $classDepth) {
                $currentClass  = null;
                $classDepth    = null;
                $classDecorators = [];
            }

            // Decorator: @Controller('/path'), @Get('/sub'), @Injectable(), etc.
            if (preg_match('/^\s*@([A-Za-z]+)\s*\(?\s*[\'"]?([^\'")\s]*)[\'"]?/', $line, $dm)) {
                $pendingDecorators[] = ['type' => $dm[1], 'value' => $dm[2]];
                continue;
            }

            if (preg_match(self::NAMESPACE_PATTERN, $trim, $namespaceMatch)) {
                if (in_array($depthBefore, $classDeclarationDepths, true)) {
                    $namespaceNames = ($namespaceMatch['global'] ?? '') === 'global'
                        ? []
                        : $this->namespaceNames($namespaceMatch['name']);
                    if (($namespaceMatch['open'] ?? '') === '{') {
                        $classDeclarationDepths[] = $depth;
                        foreach ($namespaceNames as $namespaceName) {
                            $namespaceStack[] = ['name' => $namespaceName, 'depth' => $depth];
                        }
                    } else {
                        $pendingNamespaceNames = $namespaceNames;
                    }
                }
                continue;
            }

            if (in_array($depthBefore, $classDeclarationDepths, true) && $this->isUnmodeledDeclaration($trim, $depthBefore)) {
                $diagnostics[] = ['line' => $lineNo, 'text' => strlen($trim) > 120 ? substr($trim, 0, 117) . '...' : $trim];
            }

            // Class declaration
            if (preg_match(self::CLASS_DECLARATION, $trim, $m)) {
                if (!in_array($depthBefore, $classDeclarationDepths, true)) {
                    $suppressedClassDepth = $depthBefore;
                    $pendingDecorators = [];
                    continue;
                }
                $currentClass = $m[1];
                $qualifiedClass = $this->namespacedModule($module, $namespaceStack) . '.' . $currentClass;
                $classShortNames[$currentClass][$qualifiedClass] = true;
                $classMembers[$qualifiedClass] ??= [];
                $classDeclarationLines[$qualifiedClass] ??= $lineNo;
                $classDepth       = $depthBefore;
                $classDecorators  = $pendingDecorators;
                $pendingDecorators = [];
                continue;
            }

            // Export default function: export default function foo() or anonymous
            if (preg_match('/^export\s+default\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $fn       = $m[1];
                $functionModule = $this->namespacedModule($module, $namespaceStack);
                $metadata = $this->withInferredFunctionEntrypointMetadata(
                    $this->buildFunctionMetadata($pendingDecorators, []),
                    $file,
                    $functionModule,
                    $fn
                );
                $node     = $this->nodeFactory->create($functionModule, $fn, $file, $lineNo, $this->language, $metadata ?: null);
                $nodes[]  = $node;
                $nodeTracking[count($nodes) - 1] = $this->initialTracking($trim, $depthBefore, $lineNo, $lexicalState['lastOpenedBraceIsBody']);
                $topLevel[$this->namespacedSymbolKey($namespaceStack, $fn)] = $node->id();
                $pendingDecorators = [];
                continue;
            }

            // Export function: export function foo() or export async function foo()
            if (preg_match('/^export\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $fn       = $m[1];
                $functionModule = $this->namespacedModule($module, $namespaceStack);
                $metadata = $this->withInferredFunctionEntrypointMetadata(
                    $this->buildFunctionMetadata($pendingDecorators, []),
                    $file,
                    $functionModule,
                    $fn
                );
                $node     = $this->nodeFactory->create($functionModule, $fn, $file, $lineNo, $this->language, $metadata ?: null);
                $nodes[]  = $node;
                $nodeTracking[count($nodes) - 1] = $this->initialTracking($trim, $depthBefore, $lineNo, $lexicalState['lastOpenedBraceIsBody']);
                $topLevel[$this->namespacedSymbolKey($namespaceStack, $fn)] = $node->id();
                $pendingDecorators = [];
                continue;
            }

            // Export arrow const: export const foo = (async)? (
            if (preg_match('/^export\s+const\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $trim, $m)
                && isset($arrowDeclarationStarts[$lineNo])
            ) {
                $fn       = $m[1];
                $functionModule = $this->namespacedModule($module, $namespaceStack);
                $metadata = $this->withInferredFunctionEntrypointMetadata(
                    $this->buildFunctionMetadata($pendingDecorators, []),
                    $file,
                    $functionModule,
                    $fn
                );
                $node     = $this->nodeFactory->create($functionModule, $fn, $file, $lineNo, $this->language, $metadata ?: null);
                $nodes[]  = $node;
                $nodeTracking[count($nodes) - 1] = $this->initialTracking(
                    $trim,
                    $depthBefore,
                    $lineNo,
                    $lexicalState['lastOpenedBraceIsBody'],
                    $arrowDeclarationStarts[$lineNo],
                    $this->nextStructuralLine($lines, $idx + 1, $lexicalState),
                    $templateOpen,
                );
                $topLevel[$this->namespacedSymbolKey($namespaceStack, $fn)] = $node->id();
                $pendingDecorators = [];
                continue;
            }

            // Top-level non-exported function. Many TS/JS CLIs and servers expose main/start/bootstrap
            // functions without exporting them.
            if ($depthBefore === 0 && preg_match('/^(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $fn = $m[1];
                $metadata = $this->withInferredFunctionEntrypointMetadata([], $file, $module, $fn);
                $node = $this->nodeFactory->create($module, $fn, $file, $lineNo, $this->language, $metadata ?: null);
                $nodes[] = $node;
                $nodeTracking[count($nodes) - 1] = $this->initialTracking($trim, $depthBefore, $lineNo, $lexicalState['lastOpenedBraceIsBody']);
                $topLevel[$fn] = $node->id();
                $pendingDecorators = [];
                continue;
            }

            // Top-level non-exported arrow const.
            if ($depthBefore === 0
                && preg_match('/^const\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $trim, $m)
                && isset($arrowDeclarationStarts[$lineNo])
            ) {
                $fn = $m[1];
                $metadata = $this->withInferredFunctionEntrypointMetadata([], $file, $module, $fn);
                $node = $this->nodeFactory->create($module, $fn, $file, $lineNo, $this->language, $metadata ?: null);
                $nodes[] = $node;
                $nodeTracking[count($nodes) - 1] = $this->initialTracking(
                    $trim,
                    $depthBefore,
                    $lineNo,
                    $lexicalState['lastOpenedBraceIsBody'],
                    $arrowDeclarationStarts[$lineNo],
                    $this->nextStructuralLine($lines, $idx + 1, $lexicalState),
                    $templateOpen,
                );
                $topLevel[$fn] = $node->id();
                $pendingDecorators = [];
                continue;
            }

            // Class method or arrow property (must be inside a class)
            if ($currentClass !== null
                && $classDepth !== null
                && $depthBefore === $classDepth + 1
                && $suppressedClassDepth === null
            ) {
                $className = $this->namespacedModule($module, $namespaceStack) . '.' . $currentClass;
                $classMemberLines[$className][] = $structuralLine;

                // Class method: [modifiers] methodName( or [modifiers] methodName<
                if (preg_match(
                    '/^\s+(?:async\s+)?(?:(?:public|private|protected|readonly|static|abstract|override)\s+)*([A-Za-z_$][\w$]*)\s*[(<]/',
                    $line,
                    $m
                )) {
                    $name = $m[1];
                    // Skip keywords that are not method names
                    if (!in_array($name, ['if', 'for', 'while', 'switch', 'return', 'const', 'let', 'var', 'new', 'throw', 'catch', 'try'], true)
                        && $this->looksLikeMethodDeclaration($trim)
                    ) {
                        $metadata = $this->buildMethodMetadata($pendingDecorators, $classDecorators);
                        $node     = $this->nodeFactory->create($className, $name, $file, $lineNo, $this->language, $metadata ?: null);
                        $nodes[]  = $node;
                        $classMembers[$className][$name] = $node->id();
                        $nodeTracking[count($nodes) - 1] = $this->initialTracking($trim, $depthBefore, $lineNo, $lexicalState['lastOpenedBraceIsBody']);
                        $pendingDecorators = [];
                        continue;
                    }
                }

                // Arrow property: [modifiers] name = (async)? (
                if (preg_match('/^\s+(?:(?:public|private|protected|readonly|static|abstract|override|declare|accessor|async)\s+)*([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $line, $m)) {
                    $name = $m[1];
                    if (!in_array($name, ['if', 'for', 'while', 'switch', 'return', 'const', 'let', 'var'], true)
                        && isset($arrowDeclarationStarts[$lineNo])
                    ) {
                        $metadata = $this->buildMethodMetadata($pendingDecorators, $classDecorators);
                        $node     = $this->nodeFactory->create($className, $name, $file, $lineNo, $this->language, $metadata ?: null);
                        $nodes[]  = $node;
                        $classMembers[$className][$name] = $node->id();
                        $nodeTracking[count($nodes) - 1] = $this->initialTracking(
                            $trim,
                            $depthBefore,
                            $lineNo,
                            $lexicalState['lastOpenedBraceIsBody'],
                            $arrowDeclarationStarts[$lineNo],
                            $this->nextStructuralLine($lines, $idx + 1, $lexicalState),
                            $templateOpen,
                        );
                        $pendingDecorators = [];
                        continue;
                    }
                }
            }

            // Reset pending decorators if line is not a decorator and not a blank/comment
            if ($pendingDecorators !== [] && $trim !== '' && !str_starts_with($trim, '//') && !str_starts_with($trim, '*')) {
                $pendingDecorators = [];
            }

            // Close any tracked nodes whose body returned to its startDepth on this line.
            // Two-state tracking: bodyOpened=false means we're still in a multi-line signature
            // and must wait for `{` before considering depth returns as a real close.
            foreach ($nodeTracking as $nodeIdx => $tracking) {
                if ($tracking['endLine'] !== null) {
                    continue;
                }
                if (!$tracking['bodyOpened']) {
                    if ($lexicalState['openedBodyCount'] > 0) {
                        $nodeTracking[$nodeIdx]['bodyOpened'] = true;
                        if ($depth <= $tracking['startDepth']) {
                            $nodeTracking[$nodeIdx]['endLine'] = $lineNo;
                        }
                    } elseif ($tracking['arrowLine'] === $lineNo && str_contains($structuralLine, '=>')) {
                        $nodeTracking[$nodeIdx]['bodyOpened'] = true;
                        $nodeTracking[$nodeIdx]['expressionBody'] = true;
                        $expression = substr($structuralLine, (int) strrpos($structuralLine, '=>') + 2);
                        $nodeTracking[$nodeIdx]['expressionNesting'] = $this->expressionNestingDelta($expression);
                        if (!$templateOpen && $this->expressionEndsOnLine(
                            $expression,
                            $nodeTracking[$nodeIdx]['expressionNesting'],
                            $this->nextStructuralLine($lines, $idx + 1, $lexicalState),
                        )) {
                            $nodeTracking[$nodeIdx]['endLine'] = $lineNo;
                        }
                    }
                    continue;
                }
                if ($tracking['expressionBody']) {
                    $nodeTracking[$nodeIdx]['expressionNesting'] += $this->expressionNestingDelta($structuralLine);
                    if (!$templateOpen && $this->expressionEndsOnLine(
                        $structuralLine,
                        $nodeTracking[$nodeIdx]['expressionNesting'],
                        $this->nextStructuralLine($lines, $idx + 1, $lexicalState),
                    )) {
                        $nodeTracking[$nodeIdx]['endLine'] = $lineNo;
                    }
                    continue;
                }
                if ($depth <= $tracking['startDepth']) {
                    $nodeTracking[$nodeIdx]['endLine'] = $lineNo;
                }
            }
        }

        // Reconstitute nodes with endLine in metadata for those that closed during Pass 1.
        foreach ($nodeTracking as $idx => $tracking) {
            if ($tracking['endLine'] === null) {
                continue;
            }
            $old = $nodes[$idx];
            $newMetadata = ($old->metadata() ?? []) + ['endLine' => $tracking['endLine']];
            $nodes[$idx] = $this->nodeFactory->create(
                $old->class(),
                $old->method(),
                $old->file(),
                $old->line(),
                $old->language(),
                $newMetadata
            );
        }

        $nodeEndLines = [];
        foreach ($nodes as $node) {
            $endLine = $node->metadata()['endLine'] ?? null;
            if (is_int($endLine)) {
                $nodeEndLines[$node->id()] = $endLine;
            }
        }

        $classByShortName = [];
        foreach ($classShortNames as $shortName => $qualifiedNames) {
            if (count($qualifiedNames) === 1) {
                $classByShortName[$shortName] = (string) array_key_first($qualifiedNames);
            }
        }
        $localTypes = [];
        foreach ($nodes as $node) {
            $localTypes[$node->id()] = $this->localTypesOf($node, $structuralByLine);
        }
        $hierarchy = $this->typeHierarchy($structuralByLine, $module, $classDeclarationLines, $bindings, $classByShortName);
        array_push($edges, ...$hierarchy['edges']);
        $callResolver = new TypeScriptCallResolver(
            $this->language,
            $file,
            $bindings,
            $classMembers,
            $this->classPropertyTypes($classMemberLines),
            $classByShortName,
            $this->nonClassTypeNames($structuralByLine),
            $localTypes,
            $hierarchy['superclasses'],
            $hierarchy['interfaces']
        );
        /** @var UnresolvedCall[] $unresolved */
        $unresolved = [];

        // Pass 2: collect edges.
        $currentNodeId = null;
        $currentClass  = null;
        $classQualified = null;
        $classDepth    = null;
        $depth         = 0;
        $classDeclarationDepths = [0];
        $suppressedClassDepth = null;
        $suppressedParentNodeId = null;
        /** @var array<int, array{name: string, depth: int}> */
        $namespaceStack = [];
        /** @var string[]|null */
        $pendingNamespaceNames = null;
        $pendingNamespaceBlockComment = false;
        $lexicalState = $this->newLexicalState();
        /** @var array<int, array{type: string, closing?: bool, braceDepth?: int, lastNonSpace?: string, expressionDepth?: int, attributeQuote?: string|null}> $jsxEdgeContexts */
        $jsxEdgeContexts = [['type' => 'code']];
        $jsxEdgeCodeHistory = '';

        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            if ($currentNodeId !== null
                && isset($nodeEndLines[$currentNodeId])
                && $lineNo > $nodeEndLines[$currentNodeId]
            ) {
                $currentNodeId = null;
            }
            $trim = trim($line);

            if ($pendingNamespaceNames === null && $pendingNamespaceBlockComment) {
                $namespaceToken = $this->stripNamespaceTrivia($trim, $pendingNamespaceBlockComment);
                if ($namespaceToken === null) {
                    continue;
                }
                $line = $namespaceToken;
                $trim = trim($line);
            }

            $openedPendingNamespaceNames = null;
            if ($pendingNamespaceNames !== null) {
                $namespaceToken = $this->stripNamespaceTrivia($trim, $pendingNamespaceBlockComment);
                if ($namespaceToken === null) {
                    continue;
                }
                if ($this->isNamespaceBlockOpenToken($namespaceToken, $pendingNamespaceBlockComment)) {
                    $openedPendingNamespaceNames = $pendingNamespaceNames;
                    $pendingNamespaceNames = null;
                    $line = '{';
                    $trim = '{';
                } else {
                    $pendingNamespaceNames = null;
                    $pendingNamespaceBlockComment = false;
                }
            }

            if (preg_match(self::NAMESPACE_PATTERN, $trim, $namespaceLineMatch)
                && ($namespaceLineMatch['open'] ?? '') === '{'
                && ($namespaceLineMatch['trivia'] ?? '') !== ''
            ) {
                $namespaceLineComment = $namespaceLineMatch['trivia'];
                $namespaceSuffix = $this->stripNamespaceTrivia(
                    $namespaceLineComment,
                    $pendingNamespaceBlockComment
                );
                $line = substr($line, 0, (int) strpos($line, $namespaceLineComment))
                    . ($namespaceSuffix ?? '');
                $trim = trim($line);
            }

            $depthBefore = $depth;
            $structuralMask = $this->structuralCode(
                $line,
                $lexicalState,
                isset($arrowDeclarationStarts[$lineNo]),
            );
            $structuralLine = $this->withTemplateMarker($structuralMask, $lexicalState);
            $edgeMask = $this->maskJsxTextForEdges(
                $structuralMask,
                $jsxEdgeContexts,
                $jsxEdgeCodeHistory,
                $lexicalState['genericOffsets'],
            );
            $depth += substr_count($structuralLine, '{') - substr_count($structuralLine, '}');
            $classDeclarationDepths = array_values(array_filter(
                $classDeclarationDepths,
                static fn(int $allowedDepth): bool => $allowedDepth <= $depth
            ));
            if ($suppressedClassDepth !== null && $depth <= $suppressedClassDepth) {
                $suppressedClassDepth = null;
                $currentNodeId = $suppressedParentNodeId;
                $suppressedParentNodeId = null;
            }
            while ($namespaceStack !== [] && $depth < $namespaceStack[array_key_last($namespaceStack)]['depth']) {
                array_pop($namespaceStack);
            }

            if ($openedPendingNamespaceNames !== null) {
                $classDeclarationDepths[] = $depth;
                foreach ($openedPendingNamespaceNames as $namespaceName) {
                    $namespaceStack[] = ['name' => $namespaceName, 'depth' => $depth];
                }
                continue;
            }

            if (trim($structuralLine) === '') {
                continue;
            }

            if ($suppressedClassDepth !== null) {
                continue;
            }

            if ($currentClass !== null && $classDepth !== null && $depth <= $classDepth) {
                $currentClass = null;
                $classQualified = null;
                $classDepth   = null;
            }

            if (preg_match(self::NAMESPACE_PATTERN, $trim, $namespaceMatch)) {
                if (in_array($depthBefore, $classDeclarationDepths, true)) {
                    $namespaceNames = ($namespaceMatch['global'] ?? '') === 'global'
                        ? []
                        : $this->namespaceNames($namespaceMatch['name']);
                    if (($namespaceMatch['open'] ?? '') === '{') {
                        $classDeclarationDepths[] = $depth;
                        foreach ($namespaceNames as $namespaceName) {
                            $namespaceStack[] = ['name' => $namespaceName, 'depth' => $depth];
                        }
                    } else {
                        $pendingNamespaceNames = $namespaceNames;
                    }
                }
                continue;
            }

            // Class declaration
            if (preg_match(self::CLASS_DECLARATION, $trim, $m)) {
                if (!in_array($depthBefore, $classDeclarationDepths, true)) {
                    $suppressedClassDepth = $depthBefore;
                    $suppressedParentNodeId = $currentNodeId;
                    $currentNodeId = null;
                    continue;
                }
                $currentClass = $m[1];
                $classQualified = $this->namespacedModule($module, $namespaceStack) . '.' . $currentClass;
                $classDepth   = $depthBefore;
                $currentNodeId = null;
                continue;
            }

            // Export default function
            if (preg_match('/^export\s+default\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $currentNodeId = $topLevel[$this->namespacedSymbolKey($namespaceStack, $m[1])] ?? null;
                $edgeMask = $this->maskDeclaredName($edgeMask, $m[1]);
            }

            // Export function
            if (preg_match('/^export\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $currentNodeId = $topLevel[$this->namespacedSymbolKey($namespaceStack, $m[1])] ?? null;
                $edgeMask = $this->maskDeclaredName($edgeMask, $m[1]);
            }

            // Export arrow const
            if (preg_match('/^export\s+const\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $trim, $m)
                && isset($arrowDeclarationStarts[$lineNo])
            ) {
                $currentNodeId = $topLevel[$this->namespacedSymbolKey($namespaceStack, $m[1])] ?? null;
            }

            // Top-level non-exported function
            if (preg_match('/^(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                if (isset($topLevel[$m[1]])) {
                    $currentNodeId = $topLevel[$m[1]];
                    $edgeMask = $this->maskDeclaredName($edgeMask, $m[1]);
                }
            }

            // Top-level non-exported arrow const
            if (preg_match('/^const\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $trim, $m)
                && isset($arrowDeclarationStarts[$lineNo])
            ) {
                if (isset($topLevel[$m[1]])) {
                    $currentNodeId = $topLevel[$m[1]];
                }
            }

            // Class method start
            if ($currentClass !== null
                && $classDepth !== null
                && $depthBefore === $classDepth + 1
                && $suppressedClassDepth === null
            ) {
                if (preg_match(
                    '/^\s+(?:async\s+)?(?:(?:public|private|protected|readonly|static|abstract|override)\s+)*([A-Za-z_$][\w$]*)\s*[(<]/',
                    $line,
                    $m
                )) {
                    $name = $m[1];
                    if (!in_array($name, ['if', 'for', 'while', 'switch', 'return', 'const', 'let', 'var', 'new', 'throw', 'catch', 'try'], true)
                        && $this->looksLikeMethodDeclaration($trim)
                    ) {
                        $className     = $this->namespacedModule($module, $namespaceStack) . '.' . $currentClass;
                        $tmp           = $this->nodeFactory->create($className, $name, $file, ($idx + 1), $this->language);
                        $currentNodeId = $tmp->id();
                        $edgeMask = $this->maskDeclaredName($edgeMask, $name);
                    }
                }

                if (preg_match('/^\s+(?:(?:public|private|protected|readonly|static|abstract|override|declare|accessor|async)\s+)*([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $line, $m)
                    && isset($arrowDeclarationStarts[$lineNo])
                ) {
                    $className = $this->namespacedModule($module, $namespaceStack) . '.' . $currentClass;
                    $tmp = $this->nodeFactory->create($className, $m[1], $file, ($idx + 1), $this->language);
                    $currentNodeId = $tmp->id();
                }
            }

            if ($currentNodeId === null) {
                continue;
            }

            // fetch('/url') → http:GET:{url}
            if (preg_match_all('/\bfetch\s*\(\s*[\'"]([^\'"]+)[\'"]/', $line, $httpMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($httpMatches as $httpMatch) {
                    $offset = $httpMatch[0][1];
                    if (substr($edgeMask, $offset, 5) !== 'fetch') {
                        continue;
                    }
                    $edges[] = new Edge($currentNodeId, 'http:GET:' . $httpMatch[1][0], 'fetch', 'http_call');
                }
            }

            // axios.get/post/put/delete/patch('/url')
            if (preg_match_all('/\baxios\.(get|post|put|delete|patch)\s*\(\s*[\'"]([^\'"]+)[\'"]/', $line, $httpMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($httpMatches as $httpMatch) {
                    $offset = $httpMatch[0][1];
                    if (substr($edgeMask, $offset, 6) !== 'axios.') {
                        continue;
                    }
                    $method = strtoupper($httpMatch[1][0]);
                    $edges[] = new Edge(
                        $currentNodeId,
                        'http:' . $method . ':' . $httpMatch[2][0],
                        'axios.' . $httpMatch[1][0],
                        'http_call',
                    );
                }
            }

            // Calls to top-level functions of this file or to symbols imported from another file.
            // A name preceded by `.` is a method call, handled by the receiver resolver below.
            if (preg_match_all('/(?<![\w$.])([A-Za-z_$][\w$]*)\s*\(/', $edgeMask, $allM, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($allM as $bareCall) {
                    if (preg_match('/\bnew\s+$/', substr($edgeMask, 0, $bareCall[1][1]))) {
                        continue; // `new X()` is a constructor call, handled below
                    }
                    $this->appendBareCall($edges, $callResolver, $topLevel, $namespaceStack, $bareCall[1][0], $currentNodeId, $lineNo);
                }
            }

            array_push($edges, ...$callResolver->constructorCalls($edgeMask, $lineNo, $currentNodeId));

            // A call may continue on the next structural line: `invoke\n(args)`.
            if (preg_match('/(?<![\w$.])([A-Za-z_$][\w$]*)\s*$/', $edgeMask, $continuedCall)
                && preg_match('/^(?:\(|\?\.\s*\()/', $this->nextStructuralLine($lines, $idx + 1, $lexicalState) ?? '')
            ) {
                $this->appendBareCall($edges, $callResolver, $topLevel, $namespaceStack, $continuedCall[1], $currentNodeId, $lineNo);
            }

            $memberCalls = $callResolver->memberCalls($edgeMask, $lineNo, $currentNodeId, $classQualified);
            array_push($edges, ...$memberCalls['edges']);
            array_push($unresolved, ...$memberCalls['unresolved']);
        }

        return ['nodes' => $nodes, 'edges' => $edges, 'symbols' => $symbols, 'diagnostics' => $diagnostics, 'unresolved' => $unresolved];
    }

    /**
     * Blank out the name a declaration line introduces (`go() { ... }`), keeping offsets, so the
     * declaration itself is not read as a call while the rest of the line (`{ this.helper(); }`)
     * still is.
     */
    /**
     * Code of each line (index 0 = line 1) as parse() lexes it: strings, template text, regex literals,
     * comments and JSX text/markup blanked, `${...}` and JSX `{...}` expressions kept. Null if unreadable.
     *
     * @return string[]|null
     */
    public function codeLines(string $file): ?array
    {
        $this->jsxSyntax = in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jsx', 'tsx'], true);
        $content = is_file($file) ? @file_get_contents($file) : false;
        $lines = $content === false ? false : preg_split("/\r\n|\n|\r/", $content);
        if (!is_array($lines)) {
            return null;
        }

        $arrowDeclarationStarts = $this->arrowDeclarationStarts($lines);
        $lexicalState = $this->newLexicalState();
        $jsxContexts = [['type' => 'code']];
        $codeHistory = '';
        $code = [];
        foreach ($lines as $idx => $line) {
            $structuralMask = $this->structuralCode($line, $lexicalState, isset($arrowDeclarationStarts[$idx + 1]));
            $code[] = $this->maskJsxTextForEdges($structuralMask, $jsxContexts, $codeHistory, $lexicalState['genericOffsets']);
        }

        return $code;
    }

    private function maskDeclaredName(string $mask, string $name): string
    {
        $masked = preg_replace(
            '/(?<![\w$.])' . preg_quote($name, '/') . '(?=\s*[(<])/',
            str_repeat(' ', strlen($name)),
            $mask,
            1
        );

        return $masked ?? $mask;
    }

    /**
     * Calls `name(...)`: a top-level function of this file (edge to its node) or a symbol imported
     * from another file of the project (virtual `ts_import:` edge, resolved to the real node by
     * CrossLanguageEdgeDetector). Calls to anything else are not edges.
     *
     * @param Edge[] $edges
     * @param array<string, string> $topLevel
     * @param array<int, array{name: string, depth: int}> $namespaceStack
     */
    private function appendBareCall(
        array &$edges,
        TypeScriptCallResolver $callResolver,
        array $topLevel,
        array $namespaceStack,
        string $called,
        string $currentNodeId,
        int $lineNo
    ): void {
        $targetNodeId = $this->resolveTopLevelCall($topLevel, $namespaceStack, $called);

        if ($targetNodeId !== null) {
            if ($targetNodeId !== $currentNodeId) {
                $edges[] = new Edge($currentNodeId, $targetNodeId, $called, 'ts_call');
            }

            return;
        }

        $importedCall = $callResolver->importedCall($called, $currentNodeId, $lineNo);
        if ($importedCall !== null) {
            $edges[] = $importedCall;
        }
    }

    /**
     * Declared types visible inside a node: its parameters and the typed locals of its body.
     *
     * @param array<int, string> $structuralByLine
     * @return array<string, ?string>
     */
    private function localTypesOf(Node $node, array $structuralByLine): array
    {
        $from = $node->line() ?? 1;
        $endLine = $node->metadata()['endLine'] ?? $from;
        $to = is_int($endLine) ? max($from, $endLine) : $from;

        $types = [];
        foreach (TypeScriptTypeScanner::parameters(TypeScriptTypeScanner::signatureText($structuralByLine, $from, $to)) as $parameter) {
            $types[$parameter['name']] = $parameter['type'];
        }

        $body = '';
        for ($line = $from; $line <= $to; $line++) {
            $body .= ($structuralByLine[$line] ?? '') . "\n";
        }

        return TypeScriptTypeScanner::localVariables($body) + $types;
    }

    /**
     * Declared property types of each class: typed members and constructor parameter properties.
     *
     * @param array<string, string[]> $classMemberLines
     * @return array<string, array<string, ?string>>
     */
    private function classPropertyTypes(array $classMemberLines): array
    {
        $byClass = [];
        foreach ($classMemberLines as $class => $memberLines) {
            $types = [];
            $parenDepth = 0;
            foreach ($memberLines as $memberLine) {
                // Lines inside a parameter list are parameters, not properties.
                $property = $parenDepth === 0 ? TypeScriptTypeScanner::typedProperty($memberLine) : null;
                if ($property !== null) {
                    $types[$property['name']] = $property['type'];
                }
                $parenDepth = max(0, $parenDepth + substr_count($memberLine, '(') - substr_count($memberLine, ')'));
            }

            $members = implode("\n", $memberLines);
            if (preg_match('/\bconstructor\s*\(/', $members, $constructor, PREG_OFFSET_CAPTURE)) {
                foreach (TypeScriptTypeScanner::parameters(substr($members, $constructor[0][1])) as $parameter) {
                    if ($parameter['promoted']) {
                        $types[$parameter['name']] = $parameter['type'];
                    }
                }
            }

            $byClass[$class] = $types;
        }

        return $byClass;
    }

    /**
     * Names of the `interface`/`type`/`enum` declared in the file: a call through one of them is
     * dynamic dispatch, not a call to a class that is simply outside the project.
     *
     * @param array<int, string> $structuralByLine
     * @return array<string, true>
     */
    private function nonClassTypeNames(array $structuralByLine): array
    {
        preg_match_all(
            '/^\s*(?:export\s+)?(?:default\s+)?(?:declare\s+)?(?:const\s+)?(?:interface|type|enum)\s+([A-Za-z_$][\w$]*)/m',
            implode("\n", $structuralByLine),
            $matches
        );

        return array_fill_keys($matches[1], true);
    }

    /**
     * Classes and interfaces of the file with their `extends`/`implements`, as `ts_type` pseudo-edges
     * that only CrossLanguageEdgeDetector reads (TypeScriptTypeHierarchy): an interface to itself with
     * method `interface` (the declaration; a class is known by its method nodes), and a type to
     * `ts_type:<module>.<Name>` with method `extends`/`implements` for each parent of the project (same file, relative import,
     * `ns.Name` of a namespace import). A parent from a package, a call (`extends mixin(A)`) or an
     * interface declared inside a namespace is not recorded.
     *
     * @param array<int, string> $structuralByLine
     * @param array<string, int> $classDeclarationLines
     * @param array<string, array{module: ?string, exported: string, kind: string}> $bindings
     * @param array<string, string> $classByShortName
     * @return array{edges: Edge[], superclasses: array<string, string>, interfaces: array<string, string>}
     */
    private function typeHierarchy(
        array $structuralByLine,
        string $module,
        array $classDeclarationLines,
        array $bindings,
        array $classByShortName
    ): array {
        $interfaces = [];
        $interfaceHeritage = [];
        foreach ($structuralByLine as $code) {
            if (preg_match('/^\s*(?:export\s+)?(?:default\s+)?(?:declare\s+)?interface\s+([A-Za-z_$][\w$]*)(.*)$/', $code, $match)) {
                $interfaces[$match[1]] = $module . '.' . $match[1];
                $interfaceHeritage[$match[1]] = ['extends' => $this->heritageNames($match[2], 'extends')];
            }
        }

        $keyOf = function (string $name) use ($bindings, $classByShortName, $interfaces): ?string {
            if (str_contains($name, '.')) {
                [$head, $tail] = explode('.', $name, 2);
                $binding = $bindings[$head] ?? null;

                return $binding !== null && $binding['module'] !== null && $binding['kind'] === 'namespace'
                    ? $binding['module'] . '.' . $tail
                    : null;
            }
            if (isset($classByShortName[$name]) || isset($interfaces[$name])) {
                return $classByShortName[$name] ?? $interfaces[$name];
            }
            $binding = $bindings[$name] ?? null;

            return $binding !== null && $binding['module'] !== null && $binding['kind'] !== 'namespace'
                ? $binding['module'] . '.' . $binding['exported']
                : null;
        };

        $declarations = [];
        foreach ($classDeclarationLines as $qualified => $line) {
            $header = '';
            for ($next = $line; $next < $line + 5 && isset($structuralByLine[$next]); $next++) {
                $header .= ' ' . $structuralByLine[$next];
                if (str_contains($structuralByLine[$next], '{')) {
                    break;
                }
            }
            $header = preg_match('/\bclass\s+[A-Za-z_$][\w$]*(.*)$/s', $header, $match) ? $match[1] : '';
            $declarations[$qualified] = ['class', [
                'extends' => array_slice($this->heritageNames($header, 'extends'), 0, 1),
                'implements' => $this->heritageNames($header, 'implements'),
            ]];
        }
        foreach ($interfaces as $name => $qualified) {
            $declarations[$qualified] = ['interface', $interfaceHeritage[$name]];
        }

        $edges = [];
        $superclasses = [];
        foreach ($declarations as $qualified => [$kind, $clauses]) {
            if ($kind === 'interface') {
                $edges[] = new Edge('ts_type:' . $qualified, 'ts_type:' . $qualified, $kind, TypeScriptTypeHierarchy::EDGE_TYPE);
            }
            foreach ($clauses as $clause => $names) {
                foreach ($names as $name) {
                    $key = $keyOf($name);
                    if ($key === null) {
                        continue;
                    }
                    $edges[] = new Edge('ts_type:' . $qualified, 'ts_type:' . $key, $clause, TypeScriptTypeHierarchy::EDGE_TYPE);
                    if ($kind === 'class' && $clause === 'extends') {
                        $superclasses[$qualified] = $key;
                    }
                }
            }
        }

        return ['edges' => $edges, 'superclasses' => $superclasses, 'interfaces' => $interfaces];
    }

    /**
     * Type names of an `extends`/`implements` clause in a declaration header (text after the name,
     * up to `{`), type arguments removed: `<T> extends Base<T> implements A, B {` gives `Base` / `A`, `B`.
     *
     * @return string[]
     */
    private function heritageNames(string $header, string $keyword): array
    {
        $header = explode('{', $header, 2)[0];
        do {
            $header = (string) preg_replace('/<[^<>]*>/', '', $header, -1, $count);
        } while ($count > 0);

        if (!preg_match('/\b' . $keyword . '\s+(.+?)\s*(?:\bimplements\b|$)/s', $header, $match)) {
            return [];
        }

        $names = [];
        foreach (explode(',', $match[1]) as $name) {
            $name = trim($name);
            if (preg_match('/^[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)?$/', $name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * A `function`/`class` declaration (optionally `export`, `export default`, `abstract`,
     * `async`) that none of the node-producing patterns in parse() accepts. Known cases:
     * anonymous `export default class {}` / `export default function () {}`, generators
     * (`function* name`).
     */
    private function isUnmodeledDeclaration(string $trim, int $depthBefore): bool
    {
        if (!preg_match('/^(?:export\s+(?:default\s+)?)?(?:abstract\s+)?(?:async\s+)?(?:function|class)\b/', $trim)) {
            return false;
        }

        return !preg_match(self::CLASS_DECLARATION, $trim)
            && !preg_match('/^export\s+default\s+(?:async\s+)?function\s+[A-Za-z_$][\w$]*\s*[(<]/', $trim)
            && !preg_match('/^export\s+(?:async\s+)?function\s+[A-Za-z_$][\w$]*\s*[(<]/', $trim)
            && !($depthBefore === 0 && preg_match('/^(?:async\s+)?function\s+[A-Za-z_$][\w$]*\s*[(<]/', $trim));
    }

    /**
     * Pre-pass: the re-exports of a barrel file, as `ts_reexport` pseudo-edges that only
     * CrossLanguageEdgeDetector reads (and removes): `ts_reexport:<this module>::<public name>` ->
     * `ts_reexport:<source module>::<name there>`, or `::*` on both sides for `export * from`.
     * Only the simple forms: `export { A, B as C } from './x'` (also multi-line, also `export type`)
     * and `export * from './x'`. A default re-export and `export * as ns from` are not followed.
     *
     * @param string[] $lines
     * @return Edge[]
     */
    private function parseReExports(array $lines, string $file, string $module, array $arrowDeclarationStarts): array
    {
        $edges = [];
        $buffer = '';
        $bufferLine = 0;
        $buffering = false;
        $lexicalState = $this->newLexicalState();

        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $trim = trim($line);
            if (trim($this->structuralCode($line, $lexicalState, isset($arrowDeclarationStarts[$lineNo]))) === '') {
                continue;
            }

            if ($buffering) {
                $buffer .= ' ' . $trim;
                if (str_contains($trim, '}')) {
                    $buffering = false;
                    array_push($edges, ...$this->reExportEdges($buffer, $bufferLine, $file, $module));
                    $buffer = '';
                }
                continue;
            }

            if (!preg_match('/^export\s+(?:type\s+)?[{*]/', $trim)) {
                continue;
            }

            if (str_contains($trim, 'from')) {
                array_push($edges, ...$this->reExportEdges($trim, $lineNo, $file, $module));
            } elseif (str_contains($trim, '{') && !str_contains($trim, '}')) {
                $buffering = true;
                $buffer = $trim;
                $bufferLine = $lineNo;
            }
        }

        return $edges;
    }

    /**
     * @return Edge[]
     */
    private function reExportEdges(string $statement, int $lineNo, string $file, string $module): array
    {
        if (!preg_match('/^export\s+(?:type\s+)?(.+?)\s*\bfrom\s*[\'"]([^\'"]+)[\'"]/s', $statement, $match)) {
            return [];
        }

        [, $clause, $specifier] = $match;
        $source = str_starts_with($specifier, '.') || str_starts_with($specifier, '@/')
            ? $this->resolveModulePath($file, $specifier)
            : null;
        if ($source === null) {
            return []; // package or outside the project: nothing to follow
        }

        $edge = static fn(string $public, string $name): Edge => new Edge(
            'ts_reexport:' . $module . '::' . $public,
            'ts_reexport:' . $source . '::' . $name,
            $public,
            'ts_reexport',
            Edge::RESOLVED,
            $lineNo
        );

        if (trim($clause) === '*') {
            return [$edge('*', '*')];
        }

        if (!preg_match('/^\{([^}]*)\}$/', trim($clause), $named)) {
            return []; // `export * as ns from` and anything else not simple
        }

        $edges = [];
        foreach (explode(',', $named[1]) as $member) {
            $member = trim((string) preg_replace('/^type\s+/', '', trim($member)));
            if (preg_match('/^([A-Za-z_$][\w$]*)\s+as\s+([A-Za-z_$][\w$]*)$/', $member, $aliased)) {
                [, $name, $public] = $aliased;
            } elseif (preg_match('/^[A-Za-z_$][\w$]*$/', $member)) {
                $name = $public = $member;
            } else {
                continue;
            }
            if ($name !== 'default' && $public !== 'default') {
                $edges[] = $edge($public, $name);
            }
        }

        return $edges;
    }

    /**
     * Pre-pass: every import binding of the file (local name => origin).
     *
     * `module` is the dot-notation module of a relative or `@/` import that resolves inside the
     * project, null for npm packages and anything outside it. `exported` is the name the module
     * exports (the alias is only the local name). Side-effect imports and asset imports bind nothing.
     *
     * @param string[] $lines
     * @return array<string, array{module: ?string, exported: string, kind: string}>
     */
    private function parseImports(array $lines, string $file, array $arrowDeclarationStarts): array
    {
        $bindings = [];
        $buffer   = '';
        $buffering = false;
        $lexicalState = $this->newLexicalState();

        foreach ($lines as $idx => $line) {
            $trim = trim($line);
            if (trim($this->structuralCode(
                $line,
                $lexicalState,
                isset($arrowDeclarationStarts[$idx + 1]),
            )) === '') {
                continue;
            }

            // Assemble multi-line import: import {\n  X,\n  Y,\n} from '...'
            if ($buffering) {
                $buffer .= ' ' . $trim;
                if (str_contains($trim, '}')) {
                    $buffering = false;
                    $this->processImportLine($buffer, $file, $bindings);
                    $buffer = '';
                }
                continue;
            }

            if (!str_starts_with($trim, 'import ')) {
                continue;
            }

            if (str_contains($trim, 'from')) {
                $this->processImportLine($trim, $file, $bindings);
            } elseif (str_contains($trim, '{') && !str_contains($trim, '}')) {
                // Multi-line named import starts here
                $buffering = true;
                $buffer    = $trim;
            }
        }

        return $bindings;
    }

    /**
     * Parse one (possibly assembled multi-line) import statement and add its bindings.
     *
     * @param array<string, array{module: ?string, exported: string, kind: string}> $bindings
     */
    private function processImportLine(string $line, string $file, array &$bindings): void
    {
        if (!preg_match('/^import\s+(?:type\s+)?(.+?)\s*\bfrom\s*[\'"]([^\'"]+)[\'"]/s', $line, $match)) {
            return;
        }

        [, $clause, $specifier] = $match;

        // Skip non-code asset imports
        if (preg_match('/\.(css|scss|sass|less|json|svg|png|jpg|gif|woff|ttf|eot)$/', $specifier)) {
            return;
        }

        $module = str_starts_with($specifier, '.') || str_starts_with($specifier, '@/')
            ? $this->resolveModulePath($file, $specifier)
            : null;

        // Namespace import: import * as X from '...'
        if (preg_match('/\*\s*as\s+([A-Za-z_$][\w$]*)/', $clause, $namespace)) {
            $bindings[$namespace[1]] = ['module' => $module, 'exported' => '__namespace', 'kind' => 'namespace'];
        }

        // Named import: import { X, Y as Z, type T } from '...'
        if (preg_match('/\{([^}]*)\}/', $clause, $named)) {
            foreach (explode(',', $named[1]) as $member) {
                $member = trim((string) preg_replace('/^type\s+/', '', trim($member)));
                if (preg_match('/^([A-Za-z_$][\w$]*)\s+as\s+([A-Za-z_$][\w$]*)$/', $member, $aliased)) {
                    [, $exported, $local] = $aliased;
                } elseif (preg_match('/^[A-Za-z_$][\w$]*$/', $member)) {
                    $exported = $local = $member;
                } else {
                    continue;
                }
                $isDefault = $exported === 'default';
                $bindings[$local] = [
                    'module'   => $module,
                    'exported' => $isDefault ? $local : $exported,
                    'kind'     => $isDefault ? 'default' : 'named',
                ];
            }
        }

        // Default import: import X from '...' / import X, { Y } from '...'
        $withoutOthers = (string) preg_replace(['/\{[^}]*\}/', '/\*\s*as\s+\S+/'], '', $clause);
        if (preg_match('/^\s*([A-Za-z_$][\w$]*)\s*,?\s*$/', $withoutOthers, $default)) {
            $bindings[$default[1]] = ['module' => $module, 'exported' => $default[1], 'kind' => 'default'];
        }
    }

    /**
     * Collect all top-level symbols from a TS/JS file:
     * - All import statements (including npm packages) → kind=import, sourceModule=specifier
     * - export function / export default function → kind=export_function
     * - export const (arrow fn or plain value) → kind=export_const
     * - top-level function (no export) → kind=function
     * - top-level const (no export, no arrow fn) → kind=const
     *
     * @param string[] $lines
     * @return SymbolDTO[]
     */
    private function collectSymbols(array $lines, string $file, array $arrowDeclarationStarts): array
    {
        $symbols    = [];
        $depth      = 0;
        $buffer     = '';
        $buffering  = false;
        $bufferLine = 0;
        $lexicalState = $this->newLexicalState();

        foreach ($lines as $idx => $line) {
            $lineNo      = $idx + 1;
            $trim        = trim($line);
            $depthBefore = $depth;

            $structuralLine = $this->structuralCode(
                $line,
                $lexicalState,
                isset($arrowDeclarationStarts[$lineNo]),
            );
            $depth += substr_count($structuralLine, '{') - substr_count($structuralLine, '}');

            if (trim($structuralLine) === '') {
                continue;
            }

            // Assemble multi-line import for symbol collection
            if ($buffering) {
                $buffer .= ' ' . $trim;
                if (str_contains($trim, '}')) {
                    $buffering = false;
                    $this->processImportLineForSymbols($buffer, $bufferLine, $file, $symbols);
                    $buffer    = '';
                    $bufferLine = 0;
                }
                continue;
            }

            // Only collect top-level declarations (depth was 0 at start of this line)
            if ($depthBefore !== 0) {
                continue;
            }

            // Import statement (includes npm packages — unlike parseImports which filters them)
            if (str_starts_with($trim, 'import ')) {
                // Skip type-only imports
                if (preg_match('/^import\s+type\b/', $trim)) {
                    continue;
                }
                if (str_contains($trim, 'from')) {
                    $this->processImportLineForSymbols($trim, $lineNo, $file, $symbols);
                } elseif (str_contains($trim, '{') && !str_contains($trim, '}')) {
                    $buffering  = true;
                    $buffer     = $trim;
                    $bufferLine = $lineNo;
                }
                continue;
            }

            // export default function foo()
            if (preg_match('/^export\s+default\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $symbols[] = SymbolDTO::make($m[1], 'export_function', $file, $lineNo);
                continue;
            }

            // export function foo()
            if (preg_match('/^export\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $symbols[] = SymbolDTO::make($m[1], 'export_function', $file, $lineNo);
                continue;
            }

            // export const foo = (...) => or export const foo = value
            if (preg_match('/^export\s+const\s+([A-Za-z_$][\w$]*)/', $trim, $m)) {
                $symbols[] = SymbolDTO::make($m[1], 'export_const', $file, $lineNo);
                continue;
            }

            // Top-level non-exported function
            if (preg_match('/^(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $symbols[] = SymbolDTO::make($m[1], 'function', $file, $lineNo);
                continue;
            }

            // Top-level non-exported const (skip arrow functions — they'd be caught above as export_const)
            if (preg_match('/^const\s+([A-Za-z_$][\w$]*)\s*=/', $trim, $m)) {
                // Only include plain consts, not arrow functions (to avoid duplicating flow nodes)
                if (!preg_match('/=\s*(?:async\s*)?[(<]/', $trim) && !preg_match('/=>\s*/', $trim)) {
                    $symbols[] = SymbolDTO::make($m[1], 'const', $file, $lineNo);
                }
            }
        }

        return $symbols;
    }

    /**
     * Parse one import line and append SymbolDTOs to $symbols.
     * Unlike processImportLine(), this includes npm package specifiers.
     *
     * @param SymbolDTO[] $symbols
     */
    private function processImportLineForSymbols(string $line, int $lineNo, string $file, array &$symbols): void
    {
        if (!preg_match('/from\s+[\'"]([^\'"]+)[\'"]/', $line, $fromMatch)) {
            return;
        }

        $specifier = $fromMatch[1];

        // Skip non-code asset imports
        if (preg_match('/\.(css|scss|sass|less|json|svg|png|jpg|gif|woff|ttf|eot)$/', $specifier)) {
            return;
        }

        $names = [];

        // Named imports: import { X, Y as Z } from '...' (also matches mixed: import Foo, { X } from '...')
        if (preg_match('/import\s+(?:[A-Za-z_$][\w$]*\s*,\s*)?\{([^}]+)\}/', $line, $namedMatch)) {
            foreach (preg_split('/\s*,\s*/', trim($namedMatch[1])) as $sym) {
                $sym = trim($sym);
                if (str_starts_with($sym, 'type ')) {
                    continue;
                }
                // Keep local alias after "as": import { Foo as Bar } → use "Bar" (local name)
                if (preg_match('/^(\S+)\s+as\s+(\S+)$/', $sym, $aliasM)) {
                    $sym = $aliasM[2];
                }
                if ($sym !== '') {
                    $names[] = $sym;
                }
            }
        }

        // Default import: import X from '...' or mixed import X, { ... } from '...'
        if (preg_match('/^import\s+([A-Za-z_$][\w$]*)\s*(?:,\s*\{|from)/', $line, $defMatch)) {
            $names[] = $defMatch[1];
        }

        // Namespace import: import * as X from '...'
        if ($names === [] && preg_match('/import\s+\*\s+as\s+([A-Za-z_$][\w$]*)/', $line, $nsMatch)) {
            $names[] = $nsMatch[1];
        }

        foreach ($names as $name) {
            $symbols[] = SymbolDTO::make($name, 'import', $file, $lineNo, $specifier);
        }
    }

    /**
     * Resolve an import specifier to a dot-notation module path relative to the project root.
     * Returns null for unresolvable paths (e.g. when the resolved path falls outside the project root).
     */
    private function resolveModulePath(string $currentFile, string $specifier): ?string
    {
        $root = str_replace(['\\', '/'], '/', rtrim($this->projectRoot, '/\\'));
        $dir  = str_replace(['\\', '/'], '/', dirname($currentFile));

        if (str_starts_with($specifier, '@/')) {
            // @/ alias: Next.js / Vite convention maps @/ to {root}/src/
            $rest     = substr($specifier, 2);
            $resolved = $root . '/src/' . $rest;
        } else {
            $resolved = $this->normalizePath($dir . '/' . ltrim($specifier, '/'));
        }

        // Strip TS/JS extension if present
        $resolved = (string) preg_replace('/\.(tsx?|jsx?)$/', '', $resolved);

        $rootSlash = $root . '/';
        if (str_starts_with($resolved, $rootSlash)) {
            $relative = substr($resolved, strlen($rootSlash));
        } else {
            return null;
        }

        $relative = trim($relative, '/');
        if ($relative === '') {
            return null;
        }

        return implode('.', array_map(
            NodeIdCodec::encodeTypeScriptSegment(...),
            explode('/', $relative),
        ));
    }

    /**
     * Resolve . and .. segments in a forward-slash path.
     */
    private function normalizePath(string $path): string
    {
        $leading = str_starts_with($path, '/') ? '/' : '';
        $parts   = explode('/', $path);
        $result  = [];

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($result);
            } else {
                $result[] = $part;
            }
        }

        return $leading . implode('/', $result);
    }

    /**
     * Build metadata for a class method by merging class-level and method-level decorators.
     *
     * @param array<array{type: string, value: string}> $methodDecorators
     * @param array<array{type: string, value: string}> $classDecorators
     * @return array<string, mixed>
     */
    private function buildMethodMetadata(array $methodDecorators, array $classDecorators): array
    {
        $meta = [];

        // Class-level controller path
        $classPath = '';
        foreach ($classDecorators as $dec) {
            if ($dec['type'] === 'Controller') {
                $classPath = $dec['value'];
                $meta['framework'] = 'nestjs';
            }
            if (in_array($dec['type'], ['Injectable', 'Component', 'Pipe'], true)) {
                $meta['di'] = true;
            }
        }

        // Method-level HTTP decorators
        $httpMethods = ['Get', 'Post', 'Put', 'Delete', 'Patch'];
        foreach ($methodDecorators as $dec) {
            if (in_array($dec['type'], $httpMethods, true)) {
                $meta['http_method'] = strtoupper($dec['type']);
                $meta['http_path']   = $classPath . $dec['value'];
                $meta['entrypoint_type'] = 'http';
            }
            if (in_array($dec['type'], ['Injectable', 'Component', 'Pipe'], true)) {
                $meta['di'] = true;
            }
        }

        return $meta;
    }

    /**
     * Build metadata for standalone/exported functions.
     *
     * @param array<array{type: string, value: string}> $decorators
     * @param array<array{type: string, value: string}> $classDecorators
     * @return array<string, mixed>
     */
    private function buildFunctionMetadata(array $decorators, array $classDecorators): array
    {
        $meta = [];

        foreach ($decorators as $dec) {
            if ($dec['type'] === 'Controller') {
                $meta['http_path'] = $dec['value'];
                $meta['framework'] = 'nestjs';
            }
            $httpMethods = ['Get', 'Post', 'Put', 'Delete', 'Patch'];
            if (in_array($dec['type'], $httpMethods, true)) {
                $meta['http_method'] = strtoupper($dec['type']);
                $meta['http_path']   = $dec['value'];
                $meta['entrypoint_type'] = 'http';
            }
            if (in_array($dec['type'], ['Injectable', 'Component', 'Pipe'], true)) {
                $meta['di'] = true;
            }
        }

        return $meta;
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function withInferredFunctionEntrypointMetadata(array $metadata, string $file, string $module, string $functionName): array
    {
        if (isset($metadata['entrypoint_type'])) {
            return $metadata;
        }

        $lowerName = strtolower($functionName);
        $normalizedFile = str_replace('\\', '/', strtolower($file));
        $normalizedModule = strtolower($module);

        if (in_array($functionName, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)) {
            $metadata['entrypoint_type'] = 'http';
            $metadata['http_method'] = $functionName;
            return $metadata;
        }

        $isRouteFile = preg_match('/(?:^|\/)[^\/]+\.route\.(?:tsx?|jsx?)$/', $normalizedFile) === 1;
        if (in_array($lowerName, ['handler', 'loader', 'action', 'middleware'], true)
            && ($isRouteFile || str_contains($normalizedFile, '/api/') || str_contains($normalizedFile, '/routes/') || str_contains($normalizedModule, '.route'))
        ) {
            $metadata['entrypoint_type'] = 'http';
            return $metadata;
        }

        if (in_array($lowerName, ['main', 'start', 'bootstrap', 'serve', 'runserver'], true)) {
            $metadata['entrypoint_type'] = 'cli';
            return $metadata;
        }

        if (($this->language === 'typescript' || $this->language === 'javascript')
            && str_ends_with($normalizedFile, '.tsx')
            && preg_match('/^[A-Z]/', $functionName) === 1
        ) {
            $metadata['entrypoint_type'] = 'ui';
        }

        return $metadata;
    }

    private function moduleNameFromPath(string $file): string
    {
        // Normalize both paths to forward slashes before comparing so that
        // mixed separators (e.g. Windows sys_get_temp_dir() + '/' . $name)
        // do not cause str_starts_with to fail.
        $root           = str_replace(['\\', '/'], '/', rtrim($this->projectRoot, '/\\'));
        $normalizedFile = str_replace(['\\', '/'], '/', $file);

        $relative = $normalizedFile;
        if (str_starts_with($normalizedFile, $root . '/')) {
            $relative = substr($normalizedFile, strlen($root . '/'));
        }

        // Strip known TS/JS extensions
        $relative = preg_replace('/\.(tsx?|jsx?)$/', '', $relative) ?? $relative;

        $relative = trim($relative, '/');
        if ($relative === '') {
            return 'module';
        }

        return implode('.', array_map(
            NodeIdCodec::encodeTypeScriptSegment(...),
            explode('/', $relative),
        ));
    }

    /**
     * @param array<int, array{name: string, depth: int}> $namespaceStack
     */
    private function namespacedModule(string $module, array $namespaceStack): string
    {
        if ($namespaceStack === []) {
            return $module;
        }

        $encodedNamespace = implode('.', array_map(
            NodeIdCodec::encodeTypeScriptSegment(...),
            array_column($namespaceStack, 'name'),
        ));

        return $module . '.~namespace~.' . $encodedNamespace;
    }

    /**
     * @param array<int, array{name: string, depth: int}> $namespaceStack
     */
    private function namespacedSymbolKey(array $namespaceStack, string $symbol): string
    {
        $namespace = implode('.', array_column($namespaceStack, 'name'));

        return $namespace === '' ? $symbol : $namespace . '::' . $symbol;
    }

    /**
     * Resolve a local call from the innermost namespace through each lexical ancestor.
     *
     * @param array<string, string> $topLevel
     * @param array<int, array{name: string, depth: int}> $namespaceStack
     */
    private function resolveTopLevelCall(array $topLevel, array $namespaceStack, string $symbol): ?string
    {
        for ($depth = count($namespaceStack); $depth >= 0; $depth--) {
            $key = $this->namespacedSymbolKey(array_slice($namespaceStack, 0, $depth), $symbol);
            if (isset($topLevel[$key])) {
                return $topLevel[$key];
            }
        }

        return null;
    }

    /** @return string[] */
    private function namespaceNames(string $declarationName): array
    {
        if (
            (str_starts_with($declarationName, '"') && str_ends_with($declarationName, '"'))
            || (str_starts_with($declarationName, "'") && str_ends_with($declarationName, "'"))
        ) {
            return [substr($declarationName, 1, -1)];
        }

        return explode('.', $declarationName);
    }

    /**
     * @return array{
     *     blockComment: bool,
     *     quote: string|null,
     *     escaped: bool,
     *     regex: bool,
     *     regexClass: bool,
     *     templateStack: array<int, int|null>,
     *     templateEscaped: bool,
     *     templateDelimiterSeen: bool,
     *     genericDepth: int,
     *     genericOffsets: int[],
     *     braceKinds: string[],
     *     braceScopes: string[],
     *     lastClosedBraceKind: string|null,
     *     lastOpenedBraceIsBody: bool,
     *     openedBodyCount: int,
     *     previousCode: string,
     *     jsxContexts: array<int, array{type: string, closing?: bool, braceDepth?: int, lastNonSpace?: string, expressionDepth?: int, attributeQuote?: string|null}>,
     *     jsxCodeHistory: string
     * }
     */
    private function newLexicalState(): array
    {
        return [
            'blockComment' => false,
            'quote' => null,
            'escaped' => false,
            'regex' => false,
            'regexClass' => false,
            'templateStack' => [],
            'templateEscaped' => false,
            'templateDelimiterSeen' => false,
            'genericDepth' => 0,
            'genericOffsets' => [],
            'braceKinds' => [],
            'braceScopes' => [],
            'lastClosedBraceKind' => null,
            'lastOpenedBraceIsBody' => false,
            'openedBodyCount' => 0,
            'previousCode' => '',
            'jsxContexts' => [['type' => 'code']],
            'jsxCodeHistory' => '',
        ];
    }

    /**
     * Removes lexical trivia whose braces do not change JavaScript/TypeScript block depth.
     *
     * @param array{
     *     blockComment: bool,
     *     quote: string|null,
     *     escaped: bool,
     *     regex: bool,
     *     regexClass: bool,
     *     templateStack: array<int, int|null>,
     *     templateEscaped: bool,
     *     templateDelimiterSeen: bool,
     *     genericDepth: int,
     *     genericOffsets: int[],
     *     braceKinds: string[],
     *     braceScopes: string[],
     *     lastClosedBraceKind: string|null,
     *     lastOpenedBraceIsBody: bool,
     *     openedBodyCount: int,
     *     previousCode: string,
     *     jsxContexts: array<int, array{type: string, closing?: bool, braceDepth?: int, lastNonSpace?: string, expressionDepth?: int, attributeQuote?: string|null}>,
     *     jsxCodeHistory: string
     * } $state
     */
    private function structuralCode(string $line, array &$state, bool $assignmentStartsArrow = false): string
    {
        $code = '';
        $length = strlen($line);
        $state['lastOpenedBraceIsBody'] = false;
        $state['openedBodyCount'] = 0;
        $state['templateDelimiterSeen'] = false;
        $state['genericOffsets'] = [];
        for ($index = 0; $index < $length; $index++) {
            $char = $line[$index];
            $next = $index + 1 < $length ? $line[$index + 1] : '';

            if ($state['blockComment']) {
                $code .= ' ';
                if ($char === '*' && $next === '/') {
                    $code .= ' ';
                    $state['blockComment'] = false;
                    $index++;
                }
                continue;
            }

            if ($state['quote'] !== null) {
                $code .= ' ';
                if ($state['escaped']) {
                    $state['escaped'] = false;
                } elseif ($char === '\\') {
                    $state['escaped'] = true;
                } elseif ($char === $state['quote']) {
                    $state['quote'] = null;
                }
                continue;
            }

            if ($state['templateStack'] !== []) {
                $templateIndex = array_key_last($state['templateStack']);
                if ($state['templateStack'][$templateIndex] === null) {
                    $code .= ' ';
                    if ($state['templateEscaped']) {
                        $state['templateEscaped'] = false;
                    } elseif ($char === '\\') {
                        $state['templateEscaped'] = true;
                    } elseif ($char === '`') {
                        $state['templateDelimiterSeen'] = true;
                        array_pop($state['templateStack']);
                    } elseif ($char === '$' && $next === '{') {
                        $code .= ' ';
                        $state['templateStack'][$templateIndex] = 0;
                        $index++;
                    }
                    continue;
                }
            }

            if ($state['regex']) {
                $code .= ' ';
                if ($state['escaped']) {
                    $state['escaped'] = false;
                } elseif ($char === '\\') {
                    $state['escaped'] = true;
                } elseif ($char === '[') {
                    $state['regexClass'] = true;
                } elseif ($char === ']') {
                    $state['regexClass'] = false;
                } elseif ($char === '/' && !$state['regexClass']) {
                    $state['regex'] = false;
                }
                continue;
            }

            $jsxContextIndex = array_key_last($state['jsxContexts']);
            $jsxContext = $state['jsxContexts'][$jsxContextIndex];
            if (
                $this->jsxSyntax
                && $jsxContext['type'] === 'tag'
                && ($jsxContext['braceDepth'] ?? 0) === 0
                && ($jsxContext['attributeQuote'] ?? null) !== null
            ) {
                $code .= ' ';
                if ($char === $jsxContext['attributeQuote']) {
                    $state['jsxContexts'][$jsxContextIndex]['attributeQuote'] = null;
                }
                continue;
            }

            $jsxContextIndex = array_key_last($state['jsxContexts']);
            $jsxContext = $state['jsxContexts'][$jsxContextIndex];
            $jsxExpressionDepth = $jsxContext['type'] === 'children'
                ? ($jsxContext['expressionDepth'] ?? 0)
                : ($jsxContext['braceDepth'] ?? 0);
            $inJsxText = $this->jsxSyntax
                && $jsxContext['type'] === 'children'
                && $jsxExpressionDepth === 0;
            if ($inJsxText) {
                if ($char === '<') {
                    $state['jsxContexts'][] = $this->newJsxTagContext($next);
                } elseif ($char !== '{') {
                    $code .= $char;
                    continue;
                }
            }

            $jsxContextIndex = array_key_last($state['jsxContexts']);
            $jsxContext = $state['jsxContexts'][$jsxContextIndex];
            $inJsxTagMarkup = $this->jsxSyntax
                && $jsxContext['type'] === 'tag'
                && ($jsxContext['braceDepth'] ?? 0) === 0;
            if ($inJsxTagMarkup && in_array($char, ["'", '"'], true)) {
                $state['jsxContexts'][$jsxContextIndex]['attributeQuote'] = $char;
                $code .= ' ';
                continue;
            }
            if ($inJsxTagMarkup && !in_array($char, ['{', '>'], true)) {
                if ($char === '<' && ($jsxContext['lastNonSpace'] ?? '') !== '<') {
                    $state['jsxContexts'][$jsxContextIndex]['typeArgumentDepth']++;
                }
                if (!ctype_space($char)) {
                    $state['jsxContexts'][$jsxContextIndex]['lastNonSpace'] = $char;
                }
                $code .= $char;
                continue;
            }

            if ($char === '/' && $next === '/') {
                $code .= str_repeat(' ', $length - $index);
                break;
            }
            if ($char === '/' && $next === '*') {
                $code .= '  ';
                $state['blockComment'] = true;
                $index++;
                continue;
            }
            if ($char === '`') {
                $code .= ' ';
                $state['templateDelimiterSeen'] = true;
                $state['templateStack'][] = null;
                $state['templateEscaped'] = false;
                continue;
            }
            if (in_array($char, ["'", '"'], true)) {
                $code .= ' ';
                $state['quote'] = $char;
                $state['escaped'] = false;
                continue;
            }

            if ($state['templateStack'] !== []) {
                $templateIndex = array_key_last($state['templateStack']);
                $templateDepth = $state['templateStack'][$templateIndex];
                if ($templateDepth !== null) {
                    if ($char === '}' && $templateDepth === 0) {
                        $code .= ' ';
                        $state['templateStack'][$templateIndex] = null;
                        continue;
                    }
                    if ($char === '{') {
                        $state['templateStack'][$templateIndex]++;
                    } elseif ($char === '}') {
                        $state['templateStack'][$templateIndex]--;
                    }
                }
            }
            if ($char === '/' && $this->isJsxClosingTagStart($code, $next)) {
                $code .= $char;
                continue;
            }
            if (
                $char === '/'
                && $this->startsRegexLiteral(
                    trim($this->lookbehind($state['previousCode'], $code, strlen($code))),
                    $state['lastClosedBraceKind'],
                )
            ) {
                $code .= ' ';
                $state['regex'] = true;
                $state['regexClass'] = false;
                $state['escaped'] = false;
                continue;
            }

            $startsGeneric = false;
            if ($char === '<' && !$inJsxText) {
                $genericContext = rtrim($this->lookbehind($state['previousCode'], $code, strlen($code)));
                $inDeclarationBody = end($state['braceScopes']) === 'declaration';
                $startsGeneric = $state['genericDepth'] > 0
                    || $this->startsGenericParameterList(
                        $genericContext,
                        $inDeclarationBody,
                        $assignmentStartsArrow,
                    );
            }

            $openedJsxTag = false;
            if ($this->jsxSyntax && $char === '<' && !$startsGeneric && !$inJsxText && !$inJsxTagMarkup) {
                $jsxContextIndex = array_key_last($state['jsxContexts']);
                $insideJsxExpression = ($state['jsxContexts'][$jsxContextIndex]['type'] ?? '') !== 'code';
                if ($this->startsJsxTagAt($line, $index, $state['jsxCodeHistory'], $insideJsxExpression)) {
                    $state['jsxContexts'][] = $this->newJsxTagContext($next);
                    $openedJsxTag = true;
                }
            }

            if ($char === '<' && !$openedJsxTag && $startsGeneric) {
                $state['genericDepth']++;
                $state['genericOffsets'][] = $index;
            } elseif (
                $char === '>'
                && $state['genericDepth'] > 0
                && !str_ends_with(rtrim(substr($code, -self::LOOKBEHIND_BYTES)), '=')
            ) {
                $state['genericDepth']--;
            } elseif ($char === ';' && $state['genericDepth'] > 0) {
                $state['genericDepth'] = 0;
            }

            if ($char === '{') {
                $braceContext = trim($this->lookbehind($state['previousCode'], $code, strlen($code)));
                $braceKind = $state['genericDepth'] > 0 ? 'expression' : $this->openingBraceKind($braceContext);
                $state['braceKinds'][] = $braceKind;
                $state['braceScopes'][] = $this->openingBraceScope($braceContext);
                $braceIsBody = $state['genericDepth'] === 0
                    && ($braceKind === 'block' || $this->isCallableBodyContext($braceContext));
                $state['lastOpenedBraceIsBody'] = $braceIsBody;
                if ($braceIsBody) {
                    $state['openedBodyCount']++;
                }
                $state['lastClosedBraceKind'] = null;
            } elseif ($char === '}') {
                $state['lastClosedBraceKind'] = array_pop($state['braceKinds']) ?? 'block';
                array_pop($state['braceScopes']);
            } elseif (!ctype_space($char)) {
                $state['lastClosedBraceKind'] = null;
            }

            $this->advanceStructuralJsxContext(
                $state['jsxContexts'],
                $char,
                $inJsxText,
                $inJsxTagMarkup,
                $openedJsxTag,
            );

            $code .= $char;
        }

        if (!$state['escaped']) {
            $state['quote'] = null;
        }
        $state['escaped'] = false;
        $state['regex'] = false;
        $state['regexClass'] = false;
        if (trim($code) !== '') {
            $state['previousCode'] = substr(
                trim($state['previousCode'] . ' ' . $code),
                -self::LOOKBEHIND_BYTES,
            );
            $state['jsxCodeHistory'] = substr(
                trim($state['jsxCodeHistory'] . ' ' . $code),
                -self::LOOKBEHIND_BYTES,
            );
        }

        return $code;
    }

    private function startsGenericParameterList(
        string $code,
        bool $inDeclarationBody,
        bool $assignmentStartsArrow,
    ): bool
    {
        if (preg_match('/\b(?:function|class|interface|type)\s+[A-Za-z_$][\w$]*\s*$/', $code) === 1) {
            return true;
        }

        if (
            preg_match(
                '/(?:^|[;{}])\s*'
                . '(?:(?:export|public|private|protected|readonly|static|abstract|override|declare|accessor)\s+)*'
                . '(?:(?:const|let|var)\s+)?[A-Za-z_$][\w$]*\s*=\s*(?:async\s*)?$/',
                $code,
            ) === 1
        ) {
            return $assignmentStartsArrow;
        }

        if (!$inDeclarationBody) {
            return false;
        }

        if (
            preg_match(
                '/(?:^|[;{}])\s*(?:(?:public|private|protected|readonly|static|abstract|override|async|get|set)\s+)*'
                . '([A-Za-z_$][\w$]*)\s*$/',
                $code,
                $match,
            ) !== 1
        ) {
            return false;
        }

        return !in_array(
            $match[1],
            ['if', 'for', 'while', 'switch', 'return', 'const', 'let', 'var', 'new', 'throw', 'catch', 'try'],
            true,
        );
    }

    private function openingBraceScope(string $code): string
    {
        if (preg_match('/\b(?:class|interface)\b[^{};]*$/', $code) === 1) {
            return 'declaration';
        }

        return $this->isCallableBodyContext($code) ? 'callable' : 'other';
    }

    private function startsRegexLiteral(string $code, ?string $lastClosedBraceKind): bool
    {
        $trimmed = rtrim($code);
        if ($trimmed === '') {
            return true;
        }

        if (str_ends_with($trimmed, '}')) {
            return $lastClosedBraceKind === 'block';
        }

        if (str_ends_with($trimmed, '...')) {
            return true;
        }

        if (str_ends_with($trimmed, '++') || str_ends_with($trimmed, '--')) {
            return false;
        }

        if (preg_match('/(?:^|[=(:,!&|?{}\[\];+*%~^<>\/-]|=>)\s*$/', $trimmed) === 1) {
            return true;
        }

        if ($this->followsControlHeader($trimmed)) {
            return true;
        }

        return preg_match('/\b(?:return|throw|case|delete|void|typeof|instanceof|in|of|yield|await|else|do|new|debugger)\s*$/', $trimmed) === 1
            || preg_match('/\b(?:break|continue)(?:\s+[A-Za-z_$][\w$]*)?\s*$/', $trimmed) === 1;
    }

    private function openingBraceKind(string $code): string
    {
        $trimmed = rtrim($code);
        if ($trimmed === '') {
            return 'block';
        }

        if (str_ends_with($trimmed, '=>')) {
            return 'expression';
        }

        $constructKind = $this->functionOrClassBraceKind($trimmed);
        if ($constructKind !== null) {
            return $constructKind;
        }

        if (preg_match('/\b(?:interface|enum|namespace|module|try|finally|else|do)\s*$/', $trimmed) === 1) {
            return 'block';
        }

        if (preg_match('/\b(?:class|interface|enum|namespace|module)\s+[A-Za-z_$][\w$]*(?:\s*<[^{}]+>)?\s*$/', $trimmed) === 1) {
            return 'block';
        }

        if (
            preg_match('/(?:^|[=(:,\[!&|?;+*%~^<>\/-])\s*$/', $trimmed) === 1
            || preg_match('/\b(?:return|throw|case|yield|await|new|void|typeof|delete|default)\s*$/', $trimmed) === 1
        ) {
            return 'expression';
        }

        return 'block';
    }

    private function functionOrClassBraceKind(string $code): ?string
    {
        if (preg_match_all('/\b(?:function|class)\b/', $code, $matches, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $states = $this->delimiterStatesAt($code, [...array_column($matches[0], 1), strlen($code)]);
        $codeState = array_pop($states);
        for ($index = count($matches[0]) - 1; $index >= 0; $index--) {
            if ($states[$index] !== $codeState) {
                continue;
            }

            [$keyword, $offset] = $matches[0][$index];
            $header = substr($code, $offset + strlen($keyword));
            if (
                $this->containsTopLevelSemicolon($header)
                || $this->hasCompletedConstructBody($keyword, $header)
                || ($keyword === 'function' && preg_match('/:\s*$/', $header) === 1)
                || ($keyword === 'function' && !str_contains($header, '('))
            ) {
                continue;
            }

            $prefix = rtrim(substr($code, 0, $offset));
            if ($keyword === 'function') {
                $prefix = preg_replace('/\basync\s*$/', '', $prefix) ?? $prefix;
            }

            return $this->constructStartsExpression(rtrim($prefix)) ? 'expression' : 'block';
        }

        return null;
    }

    private function isCallableBodyContext(string $code): bool
    {
        if (str_ends_with(rtrim($code), '=>')) {
            return true;
        }

        if ($this->functionOrClassBraceKind($code) !== null) {
            return true;
        }

        return preg_match(
            '/(?:^|[{};])\s*(?:(?:public|private|protected|readonly|static|abstract|override|async|get|set)\s+)*'
            . '[A-Za-z_$][\w$]*(?:\s*<[^;{}]*>)?\s*\([\s\S]*\)\s*(?::\s*[^=;{}][^=;]*)?$/',
            $code,
        ) === 1;
    }

    /**
     * Delimiter state of the text before each offset, computed in one pass over $code:
     * the parenthesis/bracket depth (never below zero) and the count of `{` minus `}`.
     * The text between two offsets has as many `{` as `}` when their balances match.
     *
     * @param list<int> $offsets ascending byte offsets
     * @return list<array{depth: array{parentheses: int, brackets: int}, braceBalance: int}>
     */
    private function delimiterStatesAt(string $code, array $offsets): array
    {
        $states = [];
        $parentheses = 0;
        $brackets = 0;
        $braceBalance = 0;
        $position = 0;
        foreach ($offsets as $offset) {
            while (($position += strcspn($code, '()[]{}', $position, $offset - $position)) < $offset) {
                $char = $code[$position++];
                if ($char === '(') {
                    $parentheses++;
                } elseif ($char === ')') {
                    $parentheses = max(0, $parentheses - 1);
                } elseif ($char === '[') {
                    $brackets++;
                } elseif ($char === ']') {
                    $brackets = max(0, $brackets - 1);
                } elseif ($char === '{') {
                    $braceBalance++;
                } else {
                    $braceBalance--;
                }
            }
            $states[] = [
                'depth' => ['parentheses' => $parentheses, 'brackets' => $brackets],
                'braceBalance' => $braceBalance,
            ];
        }

        return $states;
    }

    private function hasCompletedConstructBody(string $keyword, string $header): bool
    {
        $parentheses = 0;
        $brackets = 0;
        $bracePairs = 0;
        $openTopLevelBrace = false;
        $length = strlen($header);
        $position = 0;
        while (($position += strcspn($header, '()[]{}', $position)) < $length) {
            $char = $header[$position++];
            if ($char === '(') {
                $parentheses++;
            } elseif ($char === ')') {
                $parentheses = max(0, $parentheses - 1);
            } elseif ($char === '[') {
                $brackets++;
            } elseif ($char === ']') {
                $brackets = max(0, $brackets - 1);
            } elseif ($char === '{' && $parentheses === 0 && $brackets === 0) {
                $openTopLevelBrace = true;
            } elseif ($char === '}' && $openTopLevelBrace && $parentheses === 0 && $brackets === 0) {
                $bracePairs++;
                $openTopLevelBrace = false;
            }
        }

        if ($bracePairs === 0) {
            return false;
        }

        if ($keyword !== 'function' || $bracePairs > 1) {
            return true;
        }

        $lastParameter = strrpos($header, ')');
        return $lastParameter === false || !str_contains(substr($header, $lastParameter + 1), ':');
    }

    private function containsTopLevelSemicolon(string $code): bool
    {
        $parentheses = 0;
        $brackets = 0;
        $braces = 0;
        $length = strlen($code);
        $position = 0;
        while (($position += strcspn($code, '()[]{};', $position)) < $length) {
            $char = $code[$position++];
            if ($char === '(') {
                $parentheses++;
            } elseif ($char === ')') {
                $parentheses = max(0, $parentheses - 1);
            } elseif ($char === '[') {
                $brackets++;
            } elseif ($char === ']') {
                $brackets = max(0, $brackets - 1);
            } elseif ($char === '{') {
                $braces++;
            } elseif ($char === '}') {
                $braces = max(0, $braces - 1);
            } elseif ($char === ';' && $parentheses === 0 && $brackets === 0 && $braces === 0) {
                return true;
            }
        }

        return false;
    }

    private function constructStartsExpression(string $prefix): bool
    {
        if ($prefix === '' || preg_match('/\b(?:export|export\s+default|declare)\s*$/', $prefix) === 1) {
            return false;
        }

        return preg_match('/(?:[=(:,\[!&|?;+*%~^<>\/-]|=>)\s*$/', $prefix) === 1
            || preg_match('/\b(?:return|throw|case|yield|await|new|void|typeof|delete)\s*$/', $prefix) === 1;
    }

    /**
     * The code before $end on the current line, preceded by the history of earlier
     * lines. Bounded to LOOKBEHIND_BYTES like that history, so a single huge line
     * (a minified bundle) cannot make every per-character check rescan the line.
     */
    private function lookbehind(string $history, string $line, int $end): string
    {
        $start = max(0, $end - self::LOOKBEHIND_BYTES);
        $tail = substr($line, $start, $end - $start);

        return $start > 0 ? $tail : $history . ' ' . $tail;
    }

    private function isJsxClosingTagStart(string $code, string $next): bool
    {
        return str_ends_with(rtrim(substr($code, -self::LOOKBEHIND_BYTES)), '<')
            && preg_match('/[A-Za-z_$>]/', $next) === 1;
    }

    /**
     * @param array<int, array{type: string, closing?: bool, braceDepth?: int, lastNonSpace?: string, expressionDepth?: int, attributeQuote?: string|null}> $contexts
     */
    private function maskJsxTextForEdges(
        string $structuralMask,
        array &$contexts,
        string &$codeHistory,
        array $genericOffsets = [],
    ): string
    {
        if (!$this->jsxSyntax || $structuralMask === '') {
            if (trim($structuralMask) !== '') {
                $codeHistory = substr(trim($codeHistory . ' ' . $structuralMask), -self::LOOKBEHIND_BYTES);
            }
            return $structuralMask;
        }

        $edgeMask = $structuralMask;
        $length = strlen($structuralMask);
        for ($index = 0; $index < $length; $index++) {
            $char = $structuralMask[$index];
            $contextIndex = array_key_last($contexts);
            $context = $contexts[$contextIndex];

            if ($context['type'] === 'code') {
                if ($char === '<'
                    && !in_array($index, $genericOffsets, true)
                    && $this->startsJsxTagAt($structuralMask, $index, $codeHistory, false)
                ) {
                    $edgeMask[$index] = ' ';
                    $contexts[] = $this->newJsxTagContext($structuralMask[$index + 1] ?? '');
                }
                continue;
            }

            if ($context['type'] === 'children') {
                $expressionDepth = $context['expressionDepth'] ?? 0;
                if ($expressionDepth === 0) {
                    if ($char === '<') {
                        $edgeMask[$index] = ' ';
                        $contexts[] = $this->newJsxTagContext($structuralMask[$index + 1] ?? '');
                    } elseif ($char === '{') {
                        $contexts[$contextIndex]['expressionDepth'] = 1;
                    } else {
                        $edgeMask[$index] = ' ';
                    }
                    continue;
                }

                if ($char === '<'
                    && !in_array($index, $genericOffsets, true)
                    && $this->startsJsxTagAt($structuralMask, $index, $codeHistory, true)
                ) {
                    $edgeMask[$index] = ' ';
                    $contexts[] = $this->newJsxTagContext($structuralMask[$index + 1] ?? '');
                } elseif ($char === '{') {
                    $contexts[$contextIndex]['expressionDepth'] = $expressionDepth + 1;
                } elseif ($char === '}') {
                    $contexts[$contextIndex]['expressionDepth'] = max(0, $expressionDepth - 1);
                }
                continue;
            }

            $braceDepth = $context['braceDepth'] ?? 0;
            if ($braceDepth > 0) {
                if ($char === '<'
                    && !in_array($index, $genericOffsets, true)
                    && $this->startsJsxTagAt($structuralMask, $index, $codeHistory, true)
                ) {
                    $edgeMask[$index] = ' ';
                    $contexts[] = $this->newJsxTagContext($structuralMask[$index + 1] ?? '');
                } elseif ($char === '{') {
                    $contexts[$contextIndex]['braceDepth'] = $braceDepth + 1;
                } elseif ($char === '}') {
                    $contexts[$contextIndex]['braceDepth'] = $braceDepth - 1;
                }
                continue;
            }

            $edgeMask[$index] = ' ';
            if ($char === '{') {
                $edgeMask[$index] = '{';
                $contexts[$contextIndex]['braceDepth'] = 1;
                continue;
            }
            if ($char === '<') {
                $contexts[$contextIndex]['typeArgumentDepth']++;
                continue;
            }
            if ($char === '>') {
                if (($context['typeArgumentDepth'] ?? 0) > 0) {
                    if (($context['lastNonSpace'] ?? '') === '=') {
                        continue;
                    }
                    $contexts[$contextIndex]['typeArgumentDepth']--;
                    continue;
                }
                $closing = $context['closing'] ?? false;
                $selfClosing = ($context['lastNonSpace'] ?? '') === '/';
                array_pop($contexts);
                if ($closing) {
                    if (($contexts[array_key_last($contexts)]['type'] ?? '') === 'children') {
                        array_pop($contexts);
                    }
                } elseif (!$selfClosing) {
                    $contexts[] = ['type' => 'children', 'expressionDepth' => 0];
                }
                continue;
            }
            if (!ctype_space($char)) {
                $contexts[$contextIndex]['lastNonSpace'] = $char;
            }
        }

        if (trim($structuralMask) !== '') {
            $codeHistory = substr(trim($codeHistory . ' ' . $structuralMask), -self::LOOKBEHIND_BYTES);
        }

        return $edgeMask;
    }

    /** @return array{type: string, closing: bool, braceDepth: int, lastNonSpace: string, attributeQuote: string|null, typeArgumentDepth: int} */
    private function newJsxTagContext(string $nextChar): array
    {
        return [
            'type' => 'tag',
            'closing' => $nextChar === '/',
            'braceDepth' => 0,
            'lastNonSpace' => '<',
            'attributeQuote' => null,
            'typeArgumentDepth' => 0,
        ];
    }

    /**
     * @param array<int, array{type: string, closing?: bool, braceDepth?: int, lastNonSpace?: string, expressionDepth?: int, attributeQuote?: string|null}> $contexts
     */
    private function advanceStructuralJsxContext(
        array &$contexts,
        string $char,
        bool $wasText,
        bool $wasTagMarkup,
        bool $openedTag,
    ): void {
        if (!$this->jsxSyntax || $openedTag) {
            return;
        }

        $contextIndex = array_key_last($contexts);
        $context = $contexts[$contextIndex];
        if ($wasText && $char === '{') {
            $contexts[$contextIndex]['expressionDepth'] = 1;
            return;
        }

        if ($wasTagMarkup) {
            if ($char === '{') {
                $contexts[$contextIndex]['braceDepth'] = 1;
                return;
            }
            if ($char !== '>') {
                return;
            }
            if (($context['typeArgumentDepth'] ?? 0) > 0) {
                if (($context['lastNonSpace'] ?? '') === '=') {
                    return;
                }
                $contexts[$contextIndex]['typeArgumentDepth']--;
                return;
            }

            $closing = $context['closing'] ?? false;
            $selfClosing = ($context['lastNonSpace'] ?? '') === '/';
            array_pop($contexts);
            if ($closing) {
                if (($contexts[array_key_last($contexts)]['type'] ?? '') === 'children') {
                    array_pop($contexts);
                }
            } elseif (!$selfClosing) {
                $contexts[] = ['type' => 'children', 'expressionDepth' => 0];
            }
            return;
        }

        if ($context['type'] === 'children') {
            $depth = $context['expressionDepth'] ?? 0;
            if ($depth > 0) {
                if ($char === '{') {
                    $contexts[$contextIndex]['expressionDepth'] = $depth + 1;
                } elseif ($char === '}') {
                    $contexts[$contextIndex]['expressionDepth'] = $depth - 1;
                }
            }
            return;
        }

        if ($context['type'] === 'tag') {
            $depth = $context['braceDepth'] ?? 0;
            if ($depth > 0) {
                if ($char === '{') {
                    $contexts[$contextIndex]['braceDepth'] = $depth + 1;
                } elseif ($char === '}') {
                    $contexts[$contextIndex]['braceDepth'] = $depth - 1;
                }
            }
        }
    }

    private function startsJsxTagAt(
        string $structuralMask,
        int $offset,
        string $codeHistory,
        bool $insideJsxExpression,
    ): bool {
        $next = $structuralMask[$offset + 1] ?? '';
        if ($next === '/' || $next === '>') {
            return $insideJsxExpression || $next === '>';
        }
        if (preg_match('/[A-Za-z_$]/', $next) !== 1) {
            return false;
        }
        if (preg_match(
            '/\G<[A-Za-z_$][\w$]*(?:(?:\s+extends\b[^>\r\n]*)|(?:\s*,\s*))>\s*\(/',
            $structuralMask,
            offset: $offset,
        ) === 1) {
            return false;
        }
        if ($insideJsxExpression) {
            $prefix = rtrim($this->lookbehind($codeHistory, $structuralMask, $offset));
            return $this->constructStartsExpression($prefix);
        }

        $prefix = rtrim($this->lookbehind($codeHistory, $structuralMask, $offset));
        return $this->constructStartsExpression($prefix);
    }

    private function followsControlHeader(string $code): bool
    {
        if (!str_ends_with($code, ')')) {
            return false;
        }

        $depth = 0;
        for ($index = strlen($code) - 1; $index >= 0; $index--) {
            if ($code[$index] === ')') {
                $depth++;
                continue;
            }
            if ($code[$index] !== '(') {
                continue;
            }

            $depth--;
            if ($depth === 0) {
                $prefix = rtrim(substr($code, 0, $index));

                return preg_match('/\b(?:if|while|for(?:\s+await)?|with)$/', $prefix) === 1;
            }
        }

        return false;
    }

    private function stripNamespaceTrivia(string $line, bool &$inBlockComment): ?string
    {
        $remaining = trim($line);
        while (true) {
            if ($inBlockComment) {
                $end = strpos($remaining, '*/');
                if ($end === false) {
                    return null;
                }
                $inBlockComment = false;
                $remaining = trim(substr($remaining, $end + 2));
                continue;
            }

            if ($remaining === '' || str_starts_with($remaining, '//')) {
                return null;
            }
            if (!str_starts_with($remaining, '/*')) {
                return $remaining;
            }

            $end = strpos($remaining, '*/', 2);
            if ($end === false) {
                $inBlockComment = true;
                return null;
            }
            $remaining = trim(substr($remaining, $end + 2));
        }
    }

    private function isNamespaceBlockOpenToken(string $token, bool &$inBlockComment): bool
    {
        if (!str_starts_with($token, '{')) {
            return false;
        }

        $trailingTrivia = trim(substr($token, 1));
        if ($trailingTrivia === '') {
            return true;
        }

        return $this->stripNamespaceTrivia($trailingTrivia, $inBlockComment) === null;
    }

    /**
     * Compute the initial endLine tracking state for a node based on its declaration line.
     *
     * Uses the last non-whitespace char of the trimmed declaration line as a discriminator:
     *  - `{`    body opens this line, multi-line body expected
     *  - `}`    inline body closes this line
     *  - `;`    abstract/overload, expression-bodied arrow, or inline statement — no further body
     *  - `,`,`(` multi-line signature continues; body has not opened yet
     *
     * Avoids confusing TypeScript type literals (e.g. `arg: { id: string },`) with function bodies.
     *
     * @return array{startDepth: int, endLine: int|null, bodyOpened: bool, expressionBody: bool, expressionNesting: int, arrowLine: int|null}
     */
    private function initialTracking(
        string $trim,
        int $depthBefore,
        int $lineNo,
        bool $lastOpenedBraceIsBody,
        ?int $arrowLine = null,
        ?string $nextStructuralLine = null,
        bool $templateOpen = false,
    ): array
    {
        // Expression-bodied arrow without `{` (relies on ASI for the trailing semicolon):
        // `const f = (x) => x + 1` — body is the rest of the same line.
        if ($arrowLine === $lineNo && str_contains($trim, '=>')) {
            $expression = substr($trim, (int) strrpos($trim, '=>') + 2);
            if (!str_starts_with(ltrim($expression), '{')) {
                $nesting = $this->expressionNestingDelta($expression);
                return [
                    'startDepth' => $depthBefore,
                    'endLine' => !$templateOpen && $this->expressionEndsOnLine($expression, $nesting, $nextStructuralLine)
                        ? $lineNo
                        : null,
                    'bodyOpened' => true,
                    'expressionBody' => true,
                    'expressionNesting' => $nesting,
                    'arrowLine' => $arrowLine,
                ];
            }
        }

        $lastChar = $trim !== '' ? $trim[strlen($trim) - 1] : '';

        return match ($lastChar) {
            '{'      => ['startDepth' => $depthBefore, 'endLine' => null,    'bodyOpened' => $lastOpenedBraceIsBody, 'expressionBody' => false, 'expressionNesting' => 0, 'arrowLine' => $arrowLine],
            '}', ';' => ['startDepth' => $depthBefore, 'endLine' => $lineNo, 'bodyOpened' => true, 'expressionBody' => false, 'expressionNesting' => 0, 'arrowLine' => $arrowLine],
            default  => ['startDepth' => $depthBefore, 'endLine' => null,    'bodyOpened' => false, 'expressionBody' => false, 'expressionNesting' => 0, 'arrowLine' => $arrowLine],
        };
    }

    /**
     * Distinguishes a method declaration from a function call.
     * Declarations end with `{` (body open), `}` (inline body like `foo() {}`),
     * `,`/`(`/`<` (multi-line signature), or `;` preceded by a non-`)` char
     * (abstract/overload with return type). Calls typically end with `);` or `),`.
     */
    private function looksLikeMethodDeclaration(string $trimmed): bool
    {
        if ($trimmed === '') {
            return false;
        }
        $last = $trimmed[strlen($trimmed) - 1];
        return match ($last) {
            '{', '}', ',', '(', '<', ':' => true,
            ';' => strlen($trimmed) >= 2 && $trimmed[strlen($trimmed) - 2] !== ')',
            default => false,
        };
    }

    /**
     * Finds declarations whose assigned value is itself an arrow function.
     * The arrow must appear after the outer parameter list closes; this rejects
     * ordinary multiline expressions that merely contain a nested callback.
     *
     * @param string[] $lines
     * @return array<int, int> Declaration line => outer arrow line.
     */
    private function arrowDeclarationStarts(array $lines): array
    {
        $starts = [];
        $lineCount = count($lines);
        $candidatePattern = '/^(?:(?:export|public|private|protected|readonly|static|abstract|override|declare|accessor)\s+)*'
            . '(?:(?:const|let|var)\s+)?[A-Za-z_$][\w$]*\s*=\s*(?:async\s*)?[(<]/';

        for ($start = 0; $start < $lineCount; $start++) {
            if (!preg_match($candidatePattern, trim($lines[$start]))) {
                continue;
            }
            if (!$this->isDisambiguatedTsxGenericArrowCandidate($lines, $start)) {
                continue;
            }

            $state = $this->newLexicalState();
            $parentheses = 0;
            $braces = 0;
            $brackets = 0;
            $angles = 0;
            $trackAngles = false;
            $awaitingParameters = false;
            $parameterListStarted = false;
            $parameterListClosed = false;
            $returnTypeStarted = false;
            $arrowLine = null;

            for ($idx = $start; $idx < $lineCount; $idx++) {
                $code = $this->structuralCode($lines[$idx], $state, $idx === $start);
                if ($idx === $start) {
                    $equals = strpos($code, '=');
                    $code = $equals === false ? '' : substr($code, $equals + 1);
                    $trackAngles = str_starts_with(ltrim($code), '<');
                }

                $length = strlen($code);
                for ($offset = 0; $offset < $length; $offset++) {
                    if ($parameterListClosed && !$returnTypeStarted
                        && $parentheses === 0 && $braces === 0 && $brackets === 0 && $angles === 0
                        && !ctype_space($code[$offset])
                        && !($code[$offset] === '=' && ($code[$offset + 1] ?? '') === '>')
                    ) {
                        if ($code[$offset] !== ':') {
                            break 2;
                        }
                        $returnTypeStarted = true;
                    }
                    if ($code[$offset] === '=' && ($code[$offset + 1] ?? '') === '>'
                        && $parentheses === 0 && $braces === 0 && $brackets === 0 && $angles === 0
                        && $parameterListClosed
                    ) {
                        $arrowLine = $idx + 1;
                        break 2;
                    }
                    if ($code[$offset] === '=' && ($code[$offset + 1] ?? '') === '>') {
                        $offset++;
                        continue;
                    }

                    if ($awaitingParameters && !ctype_space($code[$offset])) {
                        if ($code[$offset] !== '(') {
                            break 2;
                        }
                        $awaitingParameters = false;
                    }

                    if (!$trackAngles && $code[$offset] === '(' && $parentheses === 0 && !$parameterListStarted) {
                        $parameterListStarted = true;
                    }

                    match ($code[$offset]) {
                        '(' => $parentheses++,
                        ')' => $parentheses = max(0, $parentheses - 1),
                        '{' => $braces++,
                        '}' => $braces = max(0, $braces - 1),
                        '[' => $brackets++,
                        ']' => $brackets = max(0, $brackets - 1),
                        default => null,
                    };
                    if ($trackAngles && $code[$offset] === '<') {
                        $angles++;
                    } elseif ($trackAngles && $code[$offset] === '>') {
                        $angles = max(0, $angles - 1);
                        if ($angles === 0) {
                            $trackAngles = false;
                            $awaitingParameters = true;
                        }
                    }
                    if ($parameterListStarted && $code[$offset] === ')' && $parentheses === 0) {
                        $parameterListClosed = true;
                    }

                    if ($code[$offset] === ';'
                        && $parentheses === 0 && $braces === 0 && $brackets === 0
                    ) {
                        break 2;
                    }
                }
            }

            if ($arrowLine !== null) {
                $starts[$start + 1] = $arrowLine;
            }
        }

        return $starts;
    }

    /** @param string[] $lines */
    private function isDisambiguatedTsxGenericArrowCandidate(array $lines, int $start): bool
    {
        if (!$this->jsxSyntax) {
            return true;
        }

        $candidate = implode("\n", array_slice($lines, $start, 64));
        $equals = strpos($candidate, '=');
        if ($equals === false) {
            return false;
        }

        $value = ltrim(substr($candidate, $equals + 1));
        $value = preg_replace('/\/\*[\s\S]*?\*\/|\/\/[^\r\n]*/', ' ', $value) ?? $value;
        $value = ltrim($value);
        if (preg_match('/^async\b/', $value) === 1) {
            $value = ltrim(substr($value, strlen('async')));
        }
        if (!str_starts_with($value, '<')) {
            return true;
        }

        return preg_match(
            '/^<\s*(?:(?:const|in|out)\s+)*[A-Za-z_$][\w$]*\s*(?:,|\bextends\b\s++(?![>=]|\{\s*\.\.\.)|=)/',
            $value,
        ) === 1;
    }

    private function expressionNestingDelta(string $structuralLine): int
    {
        return substr_count($structuralLine, '(')
            + substr_count($structuralLine, '[')
            + substr_count($structuralLine, '{')
            - substr_count($structuralLine, ')')
            - substr_count($structuralLine, ']')
            - substr_count($structuralLine, '}');
    }

    private function expressionEndsOnLine(
        string $structuralLine,
        int $nesting,
        ?string $nextLine,
    ): bool
    {
        $current = rtrim($structuralLine);
        if ($current === '' || $nesting > 0) {
            return false;
        }
        if (str_ends_with($current, ';')) {
            return true;
        }
        if (preg_match('/(?:=>|[({\[.,?:=+*\/%&|!<>-]|\b(?:await|yield|new|typeof|void|delete))$/', $current)) {
            return false;
        }

        $next = ltrim((string) $nextLine);
        return $next === '' || !preg_match(
            '/^(?:[`(\[.?,:]|!\s*[.(\[]|\?\?|\?\.|&&|\|\||\*\*|===?|!==?|<=?|>=?|\+|-|\*|\/|%|&|\||(?:as|satisfies|instanceof|in)\b)/',
            $next,
        );
    }

    /**
     * @param string[] $lines
     */
    private function nextStructuralLine(array $lines, int $startIndex, array $state): ?string
    {
        for ($idx = $startIndex, $count = count($lines); $idx < $count; $idx++) {
            $structural = $this->structuralCode($lines[$idx], $state);
            $structural = trim($this->withTemplateMarker($structural, $state));
            if ($structural !== '') {
                return $structural;
            }
        }

        return null;
    }

    /**
     * @param array{templateDelimiterSeen: bool} $state
     */
    private function withTemplateMarker(string $structuralLine, array $state): string
    {
        if (!$state['templateDelimiterSeen']) {
            return $structuralLine;
        }

        return '` ' . $structuralLine;
    }
}
