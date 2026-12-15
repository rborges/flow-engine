<?php

namespace FlowEngine\Infrastructure\Repository;

use FlowEngine\Domain\Flow\SymbolDTO;
use FlowEngine\Domain\Contracts\FlowRepository;
use FlowEngine\Domain\Contracts\Flow as FlowContract;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\SymbolIndex;
use FlowEngine\Domain\Flow\UnresolvedCall;

use FlowEngine\Domain\Contracts\ProjectContext;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\ProjectScanner;
use FlowEngine\Infrastructure\Analyzer\ScanDiagnosticsProvider;
use FlowEngine\Infrastructure\Analyzer\FileParser;
use FlowEngine\Infrastructure\Analyzer\FlowBuilder;
use FlowEngine\Infrastructure\Analyzer\CrossLanguageEdgeDetector;
use FlowEngine\Infrastructure\Analyzer\EventListenerEdgeResolver;
use FlowEngine\Infrastructure\Analyzer\PolymorphicCallEdgeResolver;
use FlowEngine\Infrastructure\Analyzer\NodeIdDisambiguator;
use FlowEngine\Infrastructure\Analyzer\ProjectScopeAware;
use FlowEngine\Infrastructure\Analyzer\SourceFileGuard;
use FlowEngine\Domain\Flow\ProjectRelativePath;
use FlowEngine\Infrastructure\Cache\FlowCache;
use FlowEngine\Infrastructure\Cache\PerFileCache;
use FlowEngine\Infrastructure\Cache\AnalysisSignature;
use FlowEngine\Infrastructure\Cache\ContentFingerprint;

final class AstFlowRepository implements FlowRepository
{
    private ?Flow $flow = null;
    private ?string $cacheHash = null;
    /** Unix time the analysis behind the flow was made: when the cached flow was built, on a cache hit. */
    private ?int $analyzedAt = null;

    /** @var string[] */
    private array $duplicateIds = [];

    /** @var string[] */
    private array $scanWarnings = [];

    /** @var string[] Avisos estruturais: arquivos ignorados, colisões de ID, chamadas ambíguas. */
    private array $analysisWarnings = [];

    /** @var array<int, array{file: string, line: int, text: string}> Declarações vistas por prefixo que não viraram nó. */
    private array $parseDiagnostics = [];

    public function __construct(
        private ProjectScanner $scanner,
        private FileParser $parser,
        private FlowBuilder $builder,
        private ProjectContext $context,
        private ?FlowCache $cache = null,
        private ?CrossLanguageEdgeDetector $crossLanguageDetector = null,
        private ?PerFileCache $perFileCache = null,
        private string $analysisContext = '',
        private ?\Closure $onAnalyzed = null,
    ) {
    }

    /** @var (\Closure(string, int, int): void)|null */
    private ?\Closure $progress = null;

    /**
     * Registers a listener for the cold analysis: ($phase, $done, $total). Only called when the
     * flow cache misses, so a warm start stays silent.
     *
     * @param \Closure(string, int, int): void $listener
     */
    public function onProgress(\Closure $listener): void
    {
        $this->progress = $listener;
    }

    /**
     * @api 
     */
    public function analyze(): void
    {
        if ($this->flow !== null) {
            return;
        }

        $this->analyzeSources();
        $this->onAnalyzed?->__invoke();
    }

    private function analyzeSources(): void
    {
        // Sem boot: análise estática não executa código do projeto (autoload, platform_check).
        // Quem precisa de reflection ou execução chama boot() por conta própria.
        $files = $this->scanner->scan($this->context);
        $this->scanWarnings = $this->scanner instanceof ScanDiagnosticsProvider
            ? $this->scanner->scanWarnings()
            : [];

        $configPath = $this->context->rootPath() . DIRECTORY_SEPARATOR . 'flow-engine.json';
        $parserSignature = $this->parserSignature();
        $sourceFingerprints = $this->captureSourceFingerprints($files);
        $configFingerprint = ContentFingerprint::file($configPath);

        $cachedFlow = $this->cache?->loadValidFlow($files, $configPath, $parserSignature);
        if ($cachedFlow !== null) {
            $this->assertSourceStateUnchanged($sourceFingerprints, $configPath, $configFingerprint);
            $this->flow = $cachedFlow['flow'];
            $this->cacheHash = $cachedFlow['hash'];
            $this->analyzedAt = $cachedFlow['generatedAt'] ?? time();
            $this->duplicateIds = $cachedFlow['duplicateIds'];
            $this->analysisWarnings = $cachedFlow['analysisWarnings'];
            $this->parseDiagnostics = $cachedFlow['parseDiagnostics'];
            return;
        }

        // Ordem estável: sem isso, qual declaração homônima sobrevive depende da ordem
        // de iteração do sistema de arquivos, e o grafo varia entre máquinas.
        sort($files);

        // Cross-file resolution (Python imports) stays inside the scan: the per-file cache below
        // fingerprints exactly these files, so a result may not depend on any other.
        if ($this->parser instanceof ProjectScopeAware) {
            $this->parser->restrictToProjectFiles($files);
        }

        $cached = $this->perFileCache?->load() ?? [];
        // Python and Go edges are resolved against other project files (imports, base classes,
        // packages), so a cached entry of those languages is only valid while every source of the
        // same language is unchanged. Paths count too: moving a file changes what an import
        // resolves to. (go.mod is in the analysis context, hence in the parser signature.)
        $pythonScope = $this->languageScope($sourceFingerprints, '.py');
        $goScope = $this->languageScope($sourceFingerprints, '.go');
        $newMap  = [];
        $nodesByFile = [];
        $edgesByFile = [];
        $unresolvedByFile = [];
        $eventsByFile = [];
        $symbols = [];
        $parseDiagnostics = [];
        $guard = new SourceFileGuard();
        $skipped = [];

        $totalFiles = count($files);
        $doneFiles = 0;
        foreach ($files as $file) {
            if ($this->progress !== null) {
                ($this->progress)('parse', $doneFiles, $totalFiles);
            }
            $doneFiles++;
            // Bundles minificados não têm valor analítico e estouram a memória do
            // parser. Melhor pular e dizer que pulou do que morrer com fatal error.
            $skipReason = $guard->skipReason($file);

            if ($skipReason !== null) {
                $skipped[] = ProjectRelativePath::for($file, $this->context->rootPath())
                    . ' (' . $skipReason . ')';
                continue;
            }

            $fp = $file . '|' . $sourceFingerprints[$file] . '|parser:' . $parserSignature;
            if (str_ends_with(strtolower($file), '.py')) {
                $fp .= '|py:' . $pythonScope;
            } elseif (str_ends_with(strtolower($file), '.go')) {
                $fp .= '|go:' . $goScope;
            }

            if (isset($cached[$file]) && $cached[$file]['fp'] === $fp) {
                $entry = $cached[$file];
            } else {
                $ast      = $this->parser->parse($file);
                $rawNodes = array_map(fn(Node $n) => [
                    'class'  => $n->class(),
                    'method' => $n->method(),
                    'file'   => $n->file(),
                    'line'   => $n->line(),
                    'lang'   => $n->language(),
                    'meta'   => $n->metadata(),
                    'type'   => $n->type(),
                    'qualifier' => $n->qualifier(),
                ], $ast['nodes'] ?? []);
                $rawEdges = array_map(fn(Edge $e) => [
                    'from'   => $e->from(),
                    'to'     => $e->to(),
                    'method' => $e->method(),
                    'type'   => $e->type(),
                    'confidence' => $e->confidence(),
                    'line'   => $e->line(),
                ], $ast['edges'] ?? []);
                $rawUnresolved = array_map(
                    fn(UnresolvedCall $c) => $c->toArray(),
                    $ast['unresolved'] ?? []
                );
                $rawSymbols = array_map(fn(SymbolDTO $s) => $s->toArray(), $ast['symbols'] ?? []);
                $entry = [
                    'fp' => $fp,
                    'nodes' => $rawNodes,
                    'edges' => $rawEdges,
                    'symbols' => $rawSymbols,
                    'unresolved' => $rawUnresolved,
                    'diagnostics' => $ast['diagnostics'] ?? [],
                ];
                if (!empty($ast['events'])) {
                    $entry['events'] = $ast['events'];
                }
            }

            $newMap[$file] = $entry;

            foreach ($entry['diagnostics'] ?? [] as $diagnostic) {
                $parseDiagnostics[] = [
                    'file' => ProjectRelativePath::for($file, $this->context->rootPath()),
                    'line' => (int) $diagnostic['line'],
                    'text' => (string) $diagnostic['text'],
                ];
            }

            if (!empty($entry['events'])) {
                $eventsByFile[$file] = $entry['events'];
            }

            $nodesByFile[$file] = [];
            $edgesByFile[$file] = [];
            $unresolvedByFile[$file] = [];

            foreach ($entry['nodes'] as $nd) {
                $nodesByFile[$file][] = new Node(
                    $nd['class'],
                    $nd['method'],
                    $nd['file'],
                    $nd['line'],
                    $nd['lang'],
                    $nd['meta'] ?? null,
                    $nd['type'] ?? Node::TYPE_METHOD,
                    $nd['qualifier'] ?? null
                );
            }
            foreach ($entry['edges'] as $ed) {
                $edgesByFile[$file][] = new Edge(
                    $ed['from'],
                    $ed['to'],
                    $ed['method'],
                    $ed['type'],
                    $ed['confidence'] ?? Edge::RESOLVED,
                    isset($ed['line']) ? (int) $ed['line'] : null
                );
            }
            foreach ($entry['unresolved'] ?? [] as $ud) {
                $unresolvedByFile[$file][] = UnresolvedCall::fromArray($ud);
            }
            foreach ($entry['symbols'] ?? [] as $sd) {
                $symbols[] = new SymbolDTO(
                    $sd['id'],
                    $sd['name'],
                    $sd['kind'],
                    $sd['file'],
                    $sd['line'],
                    $sd['sourceModule'] ?? null
                );
            }
        }

        if ($this->progress !== null) {
            ($this->progress)('graph', $totalFiles, $totalFiles);
        }

        // Símbolos globais homônimos em arquivos diferentes precisam ser separados
        // ANTES do build; senão o FlowBuilder funde os dois num nó só.
        $disambiguated = (new NodeIdDisambiguator())->apply(
            $nodesByFile,
            $edgesByFile,
            $this->context->rootPath(),
            $unresolvedByFile
        );

        $nodes = $disambiguated['nodes'];
        $edges = $disambiguated['edges'];
        $analysisWarnings = array_merge(
            $this->skippedFilesWarning($skipped),
            $disambiguated['warnings']
        );

        $nodes = $this->materializeIncludedFiles($nodes, $edges, $files);

        // Registration and dispatch of an event live in different files: only now, with every
        // file parsed (or restored from the per-file cache), can they be joined into edges.
        if ($eventsByFile !== []) {
            $edges = array_merge($edges, (new EventListenerEdgeResolver())->resolve($eventsByFile, $nodes));
        }

        // The implementations of an interface or abstract method live in other files: with the
        // whole hierarchy known, each call on the declaration also reaches them, as inferred edges.
        $edges = array_merge($edges, (new PolymorphicCallEdgeResolver())->resolve($nodes, $edges));

        $unresolvedCalls = $disambiguated['unresolved'];
        if ($this->crossLanguageDetector !== null) {
            $detected = $this->crossLanguageDetector->detectWithUnresolved($nodes, $edges);
            $edges = $detected['edges'];
            array_push($unresolvedCalls, ...$detected['unresolved']);
        }

        $symbolIndex = new SymbolIndex($symbols);
        $flow = $this->builder->build($nodes, $edges, $symbolIndex, $unresolvedCalls);
        $duplicateIds = $this->builder->lastDuplicateIds();

        $analysisWarnings = array_merge($analysisWarnings, $this->emptyGraphWarning($flow->nodeCount(), count($files)));

        $this->assertSourceStateUnchanged($sourceFingerprints, $configPath, $configFingerprint);
        $this->perFileCache?->save($newMap);
        $analyzedAt = time();

        if ($this->cache) {
            $cacheHash = $this->cache->saveFlow(
                $flow,
                $files,
                $configPath,
                $duplicateIds,
                $parserSignature,
                $sourceFingerprints,
                $configFingerprint,
                $analysisWarnings,
                $parseDiagnostics,
                $analyzedAt,
            );
        }

        $this->assertSourceStateUnchanged($sourceFingerprints, $configPath, $configFingerprint);
        $this->flow = $flow;
        $this->duplicateIds = $duplicateIds;
        $this->analysisWarnings = $analysisWarnings;
        $this->parseDiagnostics = $parseDiagnostics;
        $this->cacheHash = $cacheHash ?? null;
        $this->analyzedAt = $analyzedAt;
    }

    /**
     * Warnings estruturais: arquivos ignorados, símbolos homônimos, chamadas ambíguas.
     *
     * @api
     * @return string[]
     */
    public function analysisWarnings(): array
    {
        return $this->analysisWarnings;
    }

    /**
     * Declarações que o parser reconheceu por prefixo (`def`, `class`, `function`...) e não
     * transformou em nó: o grafo não as tem, e quem lê precisa saber.
     *
     * @api
     * @return array<int, array{file: string, line: int, text: string}>
     */
    public function parseDiagnostics(): array
    {
        $this->ensureAnalyzed();
        return $this->parseDiagnostics;
    }

    /**
     * Análise vazia quase sempre é configuração (tipo de contexto, `scan.include` que não
     * existe, extensões), não um projeto sem código. Diz isso em vez de devolver um "0 nós"
     * que parece resultado. Um warning só, para não repetir a mesma causa em duas linhas.
     *
     * @return string[]
     */
    private function emptyGraphWarning(int $nodeCount, int $scannedFiles): array
    {
        if ($nodeCount > 0) {
            return [];
        }

        $diagnostics = $this->scanner instanceof ScanDiagnosticsProvider ? $this->scanner : null;
        $unscanned = $diagnostics?->unscannedSourceFiles() ?? [];
        $missing = $diagnostics?->missingIncludePaths() ?? [];
        $missingText = $missing === [] ? '' : sprintf(
            'scan.include %s not found: %s',
            count($missing) === 1 ? 'path' : 'paths',
            self::quotedList($missing)
        );

        $sourceFiles = $scannedFiles + array_sum($unscanned);
        if ($sourceFiles === 0) {
            if ($missingText !== '') {
                return [sprintf(
                    '%s (under %s); nothing was scanned. Fix scan.include in flow-engine.json, or run `init` to create one.',
                    $missingText,
                    $this->context->rootPath()
                )];
            }

            return [sprintf(
                '0 source files scanned (scan.include: %s; scan.extensions: %s); the graph is empty. Check scan.include/scan.extensions in flow-engine.json, or run `init`.',
                self::quotedList($this->context->includePaths() ?: ['.']),
                implode(', ', $this->context->extensions())
            )];
        }

        $parts = [];
        foreach ($unscanned as $extension => $count) {
            $parts[] = sprintf('%d .%s', $count, $extension);
        }
        $details = array_filter([
            $parts === [] ? '' : 'found outside the scan scope: ' . implode(', ', $parts),
            $missingText,
        ]);
        $detail = $details === [] ? '' : ' (' . implode('; ', $details) . ')';

        return [sprintf(
            '0 nodes from %d source files%s; check context.type/scan.include.',
            $sourceFiles,
            $detail
        )];
    }

    /**
     * @param array<mixed> $paths
     */
    private static function quotedList(array $paths): string
    {
        $paths = array_filter(array_map(static fn($path): string => trim((string) $path), $paths), static fn(string $path): bool => $path !== '');

        return implode(', ', array_map(static fn(string $path): string => "'" . $path . "'", $paths));
    }

    /**
     * @param string[] $skipped
     * @return string[]
     */
    private function skippedFilesWarning(array $skipped): array
    {
        if ($skipped === []) {
            return [];
        }

        $sample = array_slice($skipped, 0, 5);
        $more = count($skipped) > 5 ? sprintf(' and %d more', count($skipped) - 5) : '';

        return [sprintf(
            '%d files were skipped as generated or minified and are absent from the graph: %s%s.',
            count($skipped),
            implode(', ', $sample),
            $more
        )];
    }

    /**
     * Cria o nó-arquivo dos alvos de include que ainda não têm um.
     *
     * O parser só emite nó-arquivo para scripts (código executável de topo), mas
     * `require 'classes/AuthModel.php'` aponta para um arquivo de declaração pura.
     * Sem este passo a aresta apontaria para o vazio — e a dependência real de um
     * script sobre o arquivo que ele carrega se perderia.
     *
     * Só materializa arquivos que estão no escopo do scan: includes de vendor ou
     * de fora do projeto continuam sem nó, e o FlowBuilder descarta suas arestas.
     *
     * @param Node[]   $nodes
     * @param Edge[]   $edges
     * @param string[] $files Arquivos escaneados (caminhos absolutos)
     * @return Node[]
     */
    private function materializeIncludedFiles(array $nodes, array $edges, array $files): array
    {
        $existing = [];
        foreach ($nodes as $node) {
            $existing[$node->id()] = true;
        }

        $root = $this->context->rootPath();
        $scanned = [];
        foreach ($files as $file) {
            $scanned['file:' . ProjectRelativePath::for($file, $root)] = $file;
        }

        $created = [];
        foreach ($edges as $edge) {
            if ($edge->type() !== 'include') {
                continue;
            }

            $target = $edge->to();

            if (isset($existing[$target]) || isset($created[$target]) || !isset($scanned[$target])) {
                continue;
            }

            $created[$target] = new Node(
                substr($target, strlen('file:')),
                '__file',
                $scanned[$target],
                null,
                'php',
                null,
                Node::TYPE_FILE
            );
        }

        return array_merge($nodes, array_values($created));
    }

    /**
     * @param array<string, string> $sourceFingerprints path => fingerprint
     */
    private function languageScope(array $sourceFingerprints, string $extension): string
    {
        $sources = array_filter(
            $sourceFingerprints,
            static fn(string $path): bool => str_ends_with(strtolower($path), $extension),
            ARRAY_FILTER_USE_KEY
        );

        return hash('sha256', implode('|', array_map(
            static fn(string $path, string $fingerprint): string => $path . '=' . $fingerprint,
            array_keys($sources),
            $sources
        )));
    }

    private function parserSignature(): string
    {
        return AnalysisSignature::compute($this->analysisContext);
    }

    /**
     * @param string[] $files
     * @return array<string, string>
     */
    private function captureSourceFingerprints(array $files): array
    {
        sort($files);
        $fingerprints = [];
        foreach ($files as $file) {
            $fingerprints[$file] = ContentFingerprint::file($file, false);
        }

        return $fingerprints;
    }

    /** @param array<string, string> $expectedFingerprints */
    private function assertSourceStateUnchanged(
        array $expectedFingerprints,
        string $configPath,
        string $expectedConfigFingerprint,
    ): void {
        if ($this->cache === null && $this->perFileCache === null) {
            return;
        }

        $currentFiles = $this->scanner->scan($this->context);
        if (
            $this->captureSourceFingerprints($currentFiles) !== $expectedFingerprints
            || ContentFingerprint::file($configPath) !== $expectedConfigFingerprint
        ) {
            throw SourcesChangedDuringAnalysisException::duringAnalysis();
        }
    }

    public function getNodes(): array
    {
        $this->ensureAnalyzed();
        return $this->flow->nodes();
    }

    public function getNode(string $id): Node
    {
        $this->ensureAnalyzed();

        $node = $this->flow->node($id);

        if (!$node) {
            throw new \LogicException("Node {$id} not found");
        }

        return $node;
    }

    public function findNode(string $id): ?Node
    {
        $this->ensureAnalyzed();
        return $this->flow->node($id);
    }

    private function ensureAnalyzed(): void
    {
        if ($this->flow === null) {
            $this->analyze();
        }
    }

    public function getFlow(): FlowContract
    {
        $this->ensureAnalyzed();
        return $this->flow;
    }

    public function cacheHash(): ?string
    {
        return $this->cacheHash;
    }

    /** Unix time of the analysis behind the flow (null before analyze()); stable across loads of the same cache. */
    public function analyzedAt(): ?int
    {
        return $this->analyzedAt;
    }

    /**
     * @api
     * @return string[]
     */
    public function duplicateIds(): array
    {
        $this->ensureAnalyzed();
        return $this->duplicateIds;
    }

    /**
     * @return string[]
     */
    public function scanWarnings(): array
    {
        $this->ensureAnalyzed();
        return $this->scanWarnings;
    }

    /**
     * @return string[]
     */
    public function cacheWarnings(): array
    {
        $this->ensureAnalyzed();
        return array_values(array_unique(array_merge(
            $this->cache?->warnings() ?? [],
            $this->perFileCache?->warnings() ?? [],
        )));
    }
}
