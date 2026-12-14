<?php

namespace FlowEngine\Bootstrap;

/**
 * Progresso da análise fria na CLI, no stderr e com as mesmas linhas do servidor MCP.
 *
 * Fica calado nos primeiros segundos (projeto pequeno e cache quente não mudam de saída) e depois
 * imprime no máximo uma linha por intervalo. Só o stderr: o stdout continua JSON limpo.
 * `bin/engine.php` liga para todo comando, menos `mcp`; FLOW_ENGINE_PROGRESS=0 desliga.
 */
final class CliAnalysisProgress
{
    private static ?self $active = null;

    private ?float $startedAt = null;
    private ?float $lastPrintedAt = null;

    /** @var \Closure(): float */
    private \Closure $clock;

    /**
     * @param resource $stream
     * @param (\Closure(): float)|null $clock
     */
    public function __construct(
        private $stream,
        ?\Closure $clock = null,
        private float $delaySeconds = 2.0,
        private float $intervalSeconds = 2.0,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    public static function enable(?self $progress = null): void
    {
        if ($progress === null && getenv('FLOW_ENGINE_PROGRESS') === '0') {
            self::$active = null;
            return;
        }

        self::$active = $progress ?? new self(STDERR);
    }

    public static function disable(): void
    {
        self::$active = null;
    }

    /** @return (\Closure(string, int, int): void)|null */
    public static function listener(): ?\Closure
    {
        $progress = self::$active;

        return $progress === null ? null : $progress->report(...);
    }

    public function report(string $phase, int $done, int $total): void
    {
        $now = ($this->clock)();
        if ($this->startedAt === null || ($phase === 'parse' && $done === 0)) {
            // Primeira chamada de uma análise nova (o `watch` analisa várias vezes no mesmo processo).
            $this->startedAt = $now;
            $this->lastPrintedAt = null;
        }

        if ($phase === 'graph') {
            if ($this->lastPrintedAt !== null || $now - $this->startedAt >= $this->delaySeconds) {
                $this->write(sprintf('flow-engine: analysis: parsed %d files, building graph', $total), $now);
            }
            return;
        }

        if ($now - $this->startedAt < $this->delaySeconds) {
            return;
        }
        if ($this->lastPrintedAt !== null && $now - $this->lastPrintedAt < $this->intervalSeconds) {
            return;
        }

        $this->write(sprintf('flow-engine: analysis: parsing files %d/%d', $done, $total), $now);
    }

    private function write(string $line, float $now): void
    {
        fwrite($this->stream, $line . "\n");
        $this->lastPrintedAt = $now;
    }
}
