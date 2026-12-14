<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Analysis;

use FlowEngine\Domain\Contracts\Flow;

/**
 * Quanto das chamadas do grafo foi resolvido a um alvo.
 *
 * Conta só arestas de chamada (não herança, acesso a propriedade, include...):
 * resolved e inferred por `confidence`, unresolved pelas UnresolvedCall.
 * `unresolvedRatio` = unresolved / (resolved + inferred + unresolved), mas só para
 * linguagens cujo parser emite UnresolvedCall (`unresolvedTracked: true`: PHP, Python, TypeScript, JavaScript, Go).
 * Nas demais o ratio é null: 0 seria lido como "tudo resolvido" quando na verdade
 * o parser não registra o que não resolveu.
 */
final class CallResolution
{
    /** Tipos de aresta que representam uma chamada. */
    private const CALL_EDGE_TYPES = [
        'method_call', 'static_call', 'function_call', 'via_callable', 'event_listener',
        'ts_call', 'go_call', 'py_call', 'py_method_call',
        'import_call', 'py_import_call',
    ];

    /**
     * Linguagens cujo parser registra UnresolvedCall. Acrescentar aqui quando
     * outro parser passar a emitir.
     */
    private const UNRESOLVED_TRACKED_LANGUAGES = ['php', 'python', 'typescript', 'javascript', 'go'];

    /**
     * @return array{
     *     resolved: int, inferred: int, unresolved: int, unresolvedTracked: bool, unresolvedRatio: float|null,
     *     byLanguage?: array<string, array{resolved: int, inferred: int, unresolved: int, unresolvedTracked: bool, unresolvedRatio: float|null}>
     * }
     */
    public function summarize(Flow $flow): array
    {
        $languageOf = [];
        $anyTracked = false;
        foreach ($flow->nodes() as $node) {
            $languageOf[$node->id()] = $node->language();
            $anyTracked = $anyTracked || self::isTracked($node->language());
        }

        $total = self::emptyCounts();
        $byLanguage = [];

        foreach ($flow->edges() as $edge) {
            if (!in_array($edge->type(), self::CALL_EDGE_TYPES, true)) {
                continue;
            }

            $key = $edge->isInferred() ? 'inferred' : 'resolved';
            $total[$key]++;

            $language = $languageOf[$edge->from()] ?? null;
            if ($language !== null) {
                $byLanguage[$language] ??= self::emptyCounts();
                $byLanguage[$language][$key]++;
            }
        }

        foreach ($flow->unresolvedCalls() as $call) {
            $total['unresolved']++;
            $byLanguage[$call->language] ??= self::emptyCounts();
            $byLanguage[$call->language]['unresolved']++;
        }

        $anyTracked = $anyTracked || $total['unresolved'] > 0;
        $summary = self::withRatio($total, $anyTracked);

        if (count($byLanguage) > 1) {
            ksort($byLanguage);
            $summary['byLanguage'] = [];
            foreach ($byLanguage as $language => $counts) {
                $summary['byLanguage'][$language] = self::withRatio($counts, self::isTracked($language));
            }
        }

        return $summary;
    }

    /** @return array{resolved: int, inferred: int, unresolved: int} */
    private static function emptyCounts(): array
    {
        return ['resolved' => 0, 'inferred' => 0, 'unresolved' => 0];
    }

    private static function isTracked(?string $language): bool
    {
        return $language !== null && in_array($language, self::UNRESOLVED_TRACKED_LANGUAGES, true);
    }

    /**
     * @param array{resolved: int, inferred: int, unresolved: int} $counts
     * @return array{resolved: int, inferred: int, unresolved: int, unresolvedTracked: bool, unresolvedRatio: float|null}
     */
    private static function withRatio(array $counts, bool $tracked): array
    {
        $sum = $counts['resolved'] + $counts['inferred'] + $counts['unresolved'];
        $counts['unresolvedTracked'] = $tracked;
        $counts['unresolvedRatio'] = !$tracked
            ? null
            : ($sum > 0 ? round($counts['unresolved'] / $sum, 2) : 0.0);

        return $counts;
    }
}
