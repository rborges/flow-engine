<?php

namespace FlowEngine\Bootstrap;

/**
 * Warnings de análise do processo da CLI, num só lugar.
 *
 * Cada Container entrega aqui o que `Container::analysisWarnings()` devolveria
 * (a mesma lista que o MCP anexa) assim que termina de analisar; a saída da CLI
 * (`ConsoleIO`) lê desta fonte única. Fica desligado por padrão: servidores de
 * vida longa (MCP) não devem acumular estado.
 */
final class AnalysisWarningRegistry
{
    private static bool $enabled = false;

    /** @var array<string, true> */
    private static array $warnings = [];

    public static function enable(): void
    {
        self::$enabled = true;
    }

    public static function disable(): void
    {
        self::$enabled = false;
    }

    public static function enabled(): bool
    {
        return self::$enabled;
    }

    /** @param string[] $warnings */
    public static function record(array $warnings): void
    {
        if (!self::$enabled) {
            return;
        }

        foreach ($warnings as $warning) {
            self::$warnings[$warning] = true;
        }
    }

    /** @return string[] */
    public static function all(): array
    {
        return array_map('strval', array_keys(self::$warnings));
    }

    /** Começa uma nova rodada (ex.: um ciclo do `watch`). */
    public static function reset(): void
    {
        self::$warnings = [];
    }
}
