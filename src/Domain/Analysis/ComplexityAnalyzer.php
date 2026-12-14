<?php

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\BranchComplexityCounter;
use FlowEngine\Domain\Contracts\Flow;
use PhpParser\Node;
use PhpParser\NodeFinder;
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
        $code = file_get_contents($file);

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);

        if (!$ast) {
            return 1; // Complexidade base
        }

        // Encontrar o método específico
        $nodeFinder = new NodeFinder();
        $methods = $nodeFinder->findInstanceOf($ast, Node\Stmt\ClassMethod::class);

        foreach ($methods as $method) {
            if ($method->name->toString() === $methodName) {
                return $this->calculateComplexity($method);
            }
        }

        return 1;
    }

    /**
     * Calcula complexidade de um node AST.
     */
    private function calculateComplexity(Node $node): int
    {
        $complexity = 1; // Base complexity

        $nodeFinder = new NodeFinder();

        // 1. if, elseif, else
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Stmt\If_::class));
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Stmt\ElseIf_::class));

        // 2. Loops
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Stmt\For_::class));
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Stmt\Foreach_::class));
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Stmt\While_::class));
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Stmt\Do_::class));

        // 3. Switch cases
        $switches = $nodeFinder->findInstanceOf($node, Node\Stmt\Switch_::class);
        foreach ($switches as $switch) {
            $complexity += count($switch->cases);
        }

        // 4. Catch blocks
        $tries = $nodeFinder->findInstanceOf($node, Node\Stmt\TryCatch::class);
        foreach ($tries as $try) {
            $complexity += count($try->catches);
        }

        // 5. Ternary operators
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Expr\Ternary::class));

        // 6. Logical operators (&& e ||)
        $booleanAnd = $nodeFinder->findInstanceOf($node, Node\Expr\BinaryOp\BooleanAnd::class);
        $booleanOr = $nodeFinder->findInstanceOf($node, Node\Expr\BinaryOp\BooleanOr::class);
        $complexity += count($booleanAnd) + count($booleanOr);

        // 7. Null coalesce (??)
        $complexity += count($nodeFinder->findInstanceOf($node, Node\Expr\BinaryOp\Coalesce::class));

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