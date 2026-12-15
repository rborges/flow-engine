<?php

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\BranchComplexityCounter;
use FlowEngine\Domain\Contracts\Flow;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Analisa complexidade ciclomática de métodos.
 * 
 * Cyclomatic Complexity = 1 + número de decision points
 * 
 * Decision points:
 * - if, elseif, else
 * - for, foreach, while, do-while
 * - switch, case
 * - catch
 * - ternary (? :)
 * - logical operators (&& e ||)
 * 
 * Thresholds (McCabe):
 * - 1-10: Simple (LOW)
 * - 11-20: Moderate (MEDIUM)
 * - 21-50: Complex (HIGH)
 * - 51+: Very Complex (CRITICAL)
 */
final class ComplexityAnalyzer
{
    /**
     * Linguagens com complexidade calculada: PHP pela AST do nikic e as demais
     * por um BranchComplexityCounter registrado. Qualquer outra tem complexidade null.
     */
    public const LANGUAGES_WITH_COMPLEXITY = ['php', 'python', 'typescript', 'javascript'];

    /** @var array<string, BranchComplexityCounter> language => counter */
    private array $counters = [];

    /** @var array<string, array<string, int>> arquivo => (método => complexidade) */
    private array $complexitiesByFile = [];

    private ?Parser $parser = null;

    /**
     * @param BranchComplexityCounter[] $counters Contadores de ramos para linguagens nao-PHP
     */
    public function __construct(
        private Flow $flow,
        array $counters = []
    ) {
        foreach ($counters as $counter) {
            $this->counters[$counter->language()] = $counter;
        }
    }

    /**
     * A linguagem do no tem complexidade calculada? (Usado tambem para nao derivar
     * um score de complexidade de fan-out onde nao ha complexidade.)
     */
    public static function isComputedFor(string $language): bool
    {
        return in_array($language, self::LANGUAGES_WITH_COMPLEXITY, true);
    }

    /**
     * Calcula complexidade de um método específico.
     * 
     * @param string $file Caminho do arquivo
     * @param string $className Nome da classe
     * @param string $methodName Nome do método
     * @return int Complexidade ciclomática
     */
    public function calculateMethodComplexity(
        string $file,
        string $className,
        string $methodName
    ): int {
        return $this->complexitiesIn($file)[$methodName] ?? 1;
    }

    /**
     * Complexidade de cada método do arquivo, por nome (o primeiro método com o nome, na ordem
     * da AST, vence). Um parse por arquivo: antes era um por método, duas vezes (issue #47).
     *
     * @return array<string, int>
     */
    private function complexitiesIn(string $file): array
    {
        if (isset($this->complexitiesByFile[$file])) {
            return $this->complexitiesByFile[$file];
        }

        $code = file_get_contents($file);

        $this->parser ??= (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $this->parser->parse($code);

        $complexities = [];
        if ($ast) {
            $nodeFinder = new NodeFinder();
            foreach ($nodeFinder->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $method) {
                $complexities[$method->name->toString()] ??= $this->calculateComplexity($method);
            }
        }

        return $this->complexitiesByFile[$file] = $complexities;
    }

    /**
     * Calcula complexidade de um node AST.
     */
    private function calculateComplexity(Node $node): int
    {
        $complexity = 1; // Base complexity

        // Uma travessia só, somando cada ponto de decisão (eram doze buscas por método):
        // if/elseif, laços, um por case, um por catch, ternário, && e || e ??.
        (new NodeFinder())->find($node, static function (Node $n) use (&$complexity): bool {
            $complexity += match (true) {
                $n instanceof Node\Stmt\If_,
                $n instanceof Node\Stmt\ElseIf_,
                $n instanceof Node\Stmt\For_,
                $n instanceof Node\Stmt\Foreach_,
                $n instanceof Node\Stmt\While_,
                $n instanceof Node\Stmt\Do_,
                $n instanceof Node\Expr\Ternary,
                $n instanceof Node\Expr\BinaryOp\BooleanAnd,
                $n instanceof Node\Expr\BinaryOp\BooleanOr,
                $n instanceof Node\Expr\BinaryOp\Coalesce => 1,
                $n instanceof Node\Stmt\Switch_ => count($n->cases),
                $n instanceof Node\Stmt\TryCatch => count($n->catches),
                default => 0,
            };

            return false;
        });

        return $complexity;
    }

    /**
     * Determina nível de complexidade.
     * 
     * Baseado em thresholds de McCabe.
     * 
     * @internal 
     */
    public static function getComplexityLevel(int $complexity): string
    {
        if ($complexity >= 51) {
            return 'CRITICAL';
        }

        if ($complexity >= 21) {
            return 'HIGH';
        }

        if ($complexity >= 11) {
            return 'MEDIUM';
        }

        return 'LOW';
    }

    /**
     * Retorna todos os métodos com sua complexidade.
     *
     * Nó de linguagem sem contador (ou cujo corpo não foi localizado) tem
     * `complexity` e `level` null: "não calculado", nunca o valor base 1.
     *
     * @return array<string, array{complexity: int|null, level: string|null, language: string, file: string, line: int|null}>
     */
    public function analyzeAll(): array
    {
        $results = [];

        foreach ($this->flow->nodes() as $node) {
            if ($node->type() === \FlowEngine\Domain\Flow\Node::TYPE_CLASS) {
                continue;
            }
            $complexity = $this->complexityOf($node);

            $results[$node->id()] = [
                'complexity' => $complexity,
                'level' => $complexity === null ? null : self::getComplexityLevel($complexity),
                'language' => $node->language(),
                'file' => $node->file(),
                'line' => $node->line(),
            ];
        }

        return $results;
    }

    /**
     * Complexidade de um nó do grafo: PHP pela AST, as demais linguagens pelo contador registrado
     * (null quando não há contador ou o corpo não foi localizado).
     */
    public function complexityOf(\FlowEngine\Domain\Flow\Node $node): ?int
    {
        if ($node->language() === 'php') {
            return $this->calculateMethodComplexity($node->file(), $node->class(), $node->method());
        }

        return ($this->counters[$node->language()] ?? null)?->complexityOf($node);
    }

    /**
     * Retorna apenas métodos complexos (HIGH ou CRITICAL).
     * 
     * @api
     * @return array<string, array{complexity: int, level: string}>
     */
    public function findComplexMethods(): array
    {
        $all = $this->analyzeAll();

        return array_filter($all, function ($data) {
            return in_array($data['level'], ['HIGH', 'CRITICAL'], true);
        });
    }

    /**
     * Estatísticas gerais de complexidade.
     * 
     * @api
     */
    public function stats(): array
    {
        $all = $this->analyzeAll();

        $complexities = [];
        $notComputed = [];
        $byLevel = [
            'LOW' => 0,
            'MEDIUM' => 0,
            'HIGH' => 0,
            'CRITICAL' => 0,
        ];

        foreach ($all as $data) {
            if ($data['complexity'] === null) {
                $notComputed[$data['language']] = ($notComputed[$data['language']] ?? 0) + 1;
                continue;
            }

            $complexities[] = $data['complexity'];
            $byLevel[$data['level']]++;
        }

        ksort($notComputed);

        // Nada calculado em um grafo nao vazio: media/maximo/minimo sao "sem dado" (null), nao 0.
        $hasNoData = $complexities === [] && $all !== [];

        return [
            'total' => count($all),
            'computed' => count($complexities),
            'notComputed' => $notComputed,
            'avgComplexity' => $hasNoData ? null : (count($complexities) > 0
                ? round(array_sum($complexities) / count($complexities), 2)
                : 0),
            'maxComplexity' => $hasNoData ? null : (count($complexities) > 0 ? max($complexities) : 0),
            'minComplexity' => $hasNoData ? null : (count($complexities) > 0 ? min($complexities) : 0),
            'byLevel' => $byLevel,
        ];
    }
}