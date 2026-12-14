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
    /** `class X`, `abstract class X`, `export [default] [abstract] class X`; `class extends Base` has no name. */
    private const CLASS_DECLARATION = '/^(?:export\s+(?:default\s+)?)?(?:abstract\s+)?class\s+(?!(?:extends|implements)\b)([A-Za-z_$][\w$]*)/';

    /** Lexer of the file being read: JSX syntax depends on its extension. */
    private TypeScriptLexicalScanner $scanner;

    public function __construct(
        private readonly NodeFactory $nodeFactory,
        private readonly string $projectRoot,
        private readonly string $language = 'typescript'
    ) {
        $this->scanner = new TypeScriptLexicalScanner(false);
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
        $this->useSyntaxOf($file);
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
        $suppressedClassDepth = null;
        $namespaces = new TypeScriptNamespaceScope();
        $lexicalState = $this->scanner->newState();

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

        $arrowDeclarationStarts = (new TypeScriptArrowDetector($this->scanner))->declarationStarts($lines);

        // Pre-pass: every import binding (local name => origin), to resolve imported calls and receiver types.
        $bindings = $this->parseImports($lines, $file, $arrowDeclarationStarts);

        // Pre-pass: `export { X } from` / `export * from` (barrel files), for CrossLanguageEdgeDetector to follow.
        array_push($edges, ...$this->parseReExports($lines, $file, $module, $arrowDeclarationStarts));

        // Pre-pass: collect all symbols (imports including npm, exports, top-level identifiers).
        $symbols = $this->collectSymbols($lines, $file, $arrowDeclarationStarts);

        // Pass 1: collect nodes.
        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $line = $namespaces->prepareLine($line);
            if ($line === null) {
                continue;
            }
            $trim = trim($line);

            // Track brace depth (capture pre-update value for endLine tracking)
            $depthBefore = $depth;
            $structuralLine = $this->scanner->structuralCode(
                $line,
                $lexicalState,
                isset($arrowDeclarationStarts[$lineNo]),
            );
            $structuralLine = TypeScriptLexicalScanner::withTemplateMarker($structuralLine, $lexicalState);
            $structuralByLine[$lineNo] = $structuralLine;
            $templateOpen = $lexicalState['templateStack'] !== [];
            $depth += substr_count($structuralLine, '{') - substr_count($structuralLine, '}');
            if ($suppressedClassDepth !== null && $depth <= $suppressedClassDepth) {
                $suppressedClassDepth = null;
            }
            if ($namespaces->afterDepth($depth)) {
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

            if ($namespaces->declares($trim, $depthBefore, $depth)) {
                continue;
            }

            if ($namespaces->allowsDeclarationAt($depthBefore) && $this->isUnmodeledDeclaration($trim, $depthBefore)) {
                $diagnostics[] = ['line' => $lineNo, 'text' => strlen($trim) > 120 ? substr($trim, 0, 117) . '...' : $trim];
            }

            // Class declaration
            if (preg_match(self::CLASS_DECLARATION, $trim, $m)) {
                if (!$namespaces->allowsDeclarationAt($depthBefore)) {
                    $suppressedClassDepth = $depthBefore;
                    $pendingDecorators = [];
                    continue;
                }
                $currentClass = $m[1];
                $qualifiedClass = $namespaces->module($module) . '.' . $currentClass;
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
                $functionModule = $namespaces->module($module);
                $metadata = $this->withInferredFunctionEntrypointMetadata(
                    $this->buildFunctionMetadata($pendingDecorators, []),
                    $file,
                    $functionModule,
                    $fn
                );
                $node     = $this->nodeFactory->create($functionModule, $fn, $file, $lineNo, $this->language, $metadata ?: null);
                $nodes[]  = $node;
                $nodeTracking[count($nodes) - 1] = $this->initialTracking($trim, $depthBefore, $lineNo, $lexicalState['lastOpenedBraceIsBody']);
                $topLevel[$namespaces->symbolKey($fn)] = $node->id();
                $pendingDecorators = [];
                continue;
            }

            // Export function: export function foo() or export async function foo()
            if (preg_match('/^export\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $fn       = $m[1];
                $functionModule = $namespaces->module($module);
                $metadata = $this->withInferredFunctionEntrypointMetadata(
                    $this->buildFunctionMetadata($pendingDecorators, []),
                    $file,
                    $functionModule,
                    $fn
                );
                $node     = $this->nodeFactory->create($functionModule, $fn, $file, $lineNo, $this->language, $metadata ?: null);
                $nodes[]  = $node;
                $nodeTracking[count($nodes) - 1] = $this->initialTracking($trim, $depthBefore, $lineNo, $lexicalState['lastOpenedBraceIsBody']);
                $topLevel[$namespaces->symbolKey($fn)] = $node->id();
                $pendingDecorators = [];
                continue;
            }

            // Export arrow const: export const foo = (async)? (
            if (preg_match('/^export\s+const\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $trim, $m)
                && isset($arrowDeclarationStarts[$lineNo])
            ) {
                $fn       = $m[1];
                $functionModule = $namespaces->module($module);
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
                    $this->scanner->nextStructuralLine($lines, $idx + 1, $lexicalState),
                    $templateOpen,
                );
                $topLevel[$namespaces->symbolKey($fn)] = $node->id();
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
                    $this->scanner->nextStructuralLine($lines, $idx + 1, $lexicalState),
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
                $className = $namespaces->module($module) . '.' . $currentClass;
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
                            $this->scanner->nextStructuralLine($lines, $idx + 1, $lexicalState),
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
                            $this->scanner->nextStructuralLine($lines, $idx + 1, $lexicalState),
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
                        $this->scanner->nextStructuralLine($lines, $idx + 1, $lexicalState),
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
        $suppressedClassDepth = null;
        $suppressedParentNodeId = null;
        $namespaces = new TypeScriptNamespaceScope();
        $lexicalState = $this->scanner->newState();
        $jsxEdgeMask = new TypeScriptJsxEdgeMask($this->scanner->jsxSyntax());

        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            if ($currentNodeId !== null
                && isset($nodeEndLines[$currentNodeId])
                && $lineNo > $nodeEndLines[$currentNodeId]
            ) {
                $currentNodeId = null;
            }
            $line = $namespaces->prepareLine($line);
            if ($line === null) {
                continue;
            }
            $trim = trim($line);

            $depthBefore = $depth;
            $structuralMask = $this->scanner->structuralCode(
                $line,
                $lexicalState,
                isset($arrowDeclarationStarts[$lineNo]),
            );
            $structuralLine = TypeScriptLexicalScanner::withTemplateMarker($structuralMask, $lexicalState);
            $edgeMask = $jsxEdgeMask->mask($structuralMask, $lexicalState['genericOffsets']);
            $depth += substr_count($structuralLine, '{') - substr_count($structuralLine, '}');
            if ($suppressedClassDepth !== null && $depth <= $suppressedClassDepth) {
                $suppressedClassDepth = null;
                $currentNodeId = $suppressedParentNodeId;
                $suppressedParentNodeId = null;
            }
            if ($namespaces->afterDepth($depth)) {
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

            if ($namespaces->declares($trim, $depthBefore, $depth)) {
                continue;
            }

            // Class declaration
            if (preg_match(self::CLASS_DECLARATION, $trim, $m)) {
                if (!$namespaces->allowsDeclarationAt($depthBefore)) {
                    $suppressedClassDepth = $depthBefore;
                    $suppressedParentNodeId = $currentNodeId;
                    $currentNodeId = null;
                    continue;
                }
                $currentClass = $m[1];
                $classQualified = $namespaces->module($module) . '.' . $currentClass;
                $classDepth   = $depthBefore;
                $currentNodeId = null;
                continue;
            }

            // Export default function
            if (preg_match('/^export\s+default\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $currentNodeId = $topLevel[$namespaces->symbolKey($m[1])] ?? null;
                $edgeMask = $this->maskDeclaredName($edgeMask, $m[1]);
            }

            // Export function
            if (preg_match('/^export\s+(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*[(<]/', $trim, $m)) {
                $currentNodeId = $topLevel[$namespaces->symbolKey($m[1])] ?? null;
                $edgeMask = $this->maskDeclaredName($edgeMask, $m[1]);
            }

            // Export arrow const
            if (preg_match('/^export\s+const\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $trim, $m)
                && isset($arrowDeclarationStarts[$lineNo])
            ) {
                $currentNodeId = $topLevel[$namespaces->symbolKey($m[1])] ?? null;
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
                        $className     = $namespaces->module($module) . '.' . $currentClass;
                        $tmp           = $this->nodeFactory->create($className, $name, $file, ($idx + 1), $this->language);
                        $currentNodeId = $tmp->id();
                        $edgeMask = $this->maskDeclaredName($edgeMask, $name);
                    }
                }

                if (preg_match('/^\s+(?:(?:public|private|protected|readonly|static|abstract|override|declare|accessor|async)\s+)*([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?[(<]/', $line, $m)
                    && isset($arrowDeclarationStarts[$lineNo])
                ) {
                    $className = $namespaces->module($module) . '.' . $currentClass;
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
                    $this->appendBareCall($edges, $callResolver, $topLevel, $namespaces, $bareCall[1][0], $currentNodeId, $lineNo);
                }
            }

            array_push($edges, ...$callResolver->constructorCalls($edgeMask, $lineNo, $currentNodeId));

            // A call may continue on the next structural line: `invoke\n(args)`.
            if (preg_match('/(?<![\w$.])([A-Za-z_$][\w$]*)\s*$/', $edgeMask, $continuedCall)
                && preg_match('/^(?:\(|\?\.\s*\()/', $this->scanner->nextStructuralLine($lines, $idx + 1, $lexicalState) ?? '')
            ) {
                $this->appendBareCall($edges, $callResolver, $topLevel, $namespaces, $continuedCall[1], $currentNodeId, $lineNo);
            }

            $memberCalls = $callResolver->memberCalls($edgeMask, $lineNo, $currentNodeId, $classQualified);
            array_push($edges, ...$memberCalls['edges']);
            array_push($unresolved, ...$memberCalls['unresolved']);
        }

        return ['nodes' => $nodes, 'edges' => $edges, 'symbols' => $symbols, 'diagnostics' => $diagnostics, 'unresolved' => $unresolved];
    }

    /**
     * Code of each line (index 0 = line 1) as parse() lexes it: strings, template text, regex literals,
     * comments and JSX text/markup blanked, `${...}` and JSX `{...}` expressions kept. Null if unreadable.
     *
     * @return string[]|null
     */
    public function codeLines(string $file): ?array
    {
        $this->useSyntaxOf($file);
        $content = is_file($file) ? @file_get_contents($file) : false;
        $lines = $content === false ? false : preg_split("/\r\n|\n|\r/", $content);
        if (!is_array($lines)) {
            return null;
        }

        $arrowDeclarationStarts = (new TypeScriptArrowDetector($this->scanner))->declarationStarts($lines);
        $lexicalState = $this->scanner->newState();
        $jsxEdgeMask = new TypeScriptJsxEdgeMask($this->scanner->jsxSyntax());
        $code = [];
        foreach ($lines as $idx => $line) {
            $structuralMask = $this->scanner->structuralCode($line, $lexicalState, isset($arrowDeclarationStarts[$idx + 1]));
            $code[] = $jsxEdgeMask->mask($structuralMask, $lexicalState['genericOffsets']);
        }

        return $code;
    }

    /** JSX syntax (`<p>text</p>`) is read only in .jsx/.tsx files. */
    private function useSyntaxOf(string $file): void
    {
        $this->scanner = new TypeScriptLexicalScanner(
            in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jsx', 'tsx'], true)
        );
    }

    /**
     * Blank out the name a declaration line introduces (`go() { ... }`), keeping offsets, so the
     * declaration itself is not read as a call while the rest of the line (`{ this.helper(); }`)
     * still is.
     */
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
     */
    private function appendBareCall(
        array &$edges,
        TypeScriptCallResolver $callResolver,
        array $topLevel,
        TypeScriptNamespaceScope $namespaces,
        string $called,
        string $currentNodeId,
        int $lineNo
    ): void {
        $targetNodeId = $namespaces->resolve($topLevel, $called);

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
        $lexicalState = $this->scanner->newState();

        foreach ($lines as $idx => $line) {
            $lineNo = $idx + 1;
            $trim = trim($line);
            if (trim($this->scanner->structuralCode($line, $lexicalState, isset($arrowDeclarationStarts[$lineNo]))) === '') {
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
        $lexicalState = $this->scanner->newState();

        foreach ($lines as $idx => $line) {
            $trim = trim($line);
            if (trim($this->scanner->structuralCode(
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
        $lexicalState = $this->scanner->newState();

        foreach ($lines as $idx => $line) {
            $lineNo      = $idx + 1;
            $trim        = trim($line);
            $depthBefore = $depth;

            $structuralLine = $this->scanner->structuralCode(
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
}
