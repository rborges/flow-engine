<?php

namespace FlowEngine\Infrastructure\Config;

use FlowEngine\Domain\Analysis\ArchitectureValidator;

/**
 * Leitura de `architecture.unknownThreshold`: valor entre 0 e 1, ou o padrão com aviso.
 * Um valor inválido nunca vira o padrão em silêncio.
 */
final class UnknownThresholdSetting
{
    /**
     * @param array<string, mixed> $architectureSection a seção `architecture` do flow-engine.json
     * @return array{value: float, warning: ?string}
     */
    public static function from(mixed $architectureSection): array
    {
        $default = ArchitectureValidator::DEFAULT_UNKNOWN_THRESHOLD;
        if (!is_array($architectureSection) || !array_key_exists('unknownThreshold', $architectureSection)
            || $architectureSection['unknownThreshold'] === null
        ) {
            return ['value' => $default, 'warning' => null];
        }

        $raw = $architectureSection['unknownThreshold'];
        if ((is_int($raw) || is_float($raw)) && $raw >= 0 && $raw <= 1) {
            return ['value' => (float) $raw, 'warning' => null];
        }

        return [
            'value' => $default,
            'warning' => sprintf(
                'architecture.unknownThreshold in flow-engine.json must be a number between 0 and 1 (got %s); using the default %s.',
                json_encode($raw, JSON_UNESCAPED_SLASHES),
                $default
            ),
        ];
    }
}
