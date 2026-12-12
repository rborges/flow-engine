<?php

namespace FlowEngine\Infrastructure\Watch;

use FlowEngine\Infrastructure\Repository\SourcesChangedDuringAnalysisException;

/**
 * Laço do `watch`: espera mudança, reanalisa e emite eventos.
 *
 * Só o boot é fatal (quem chama o `analyze` inicial antes de criar o laço).
 * Daí em diante nada derruba o processo: toda falha vira evento `error`/`warning`
 * e o watch segue observando. Estado degradado (retry, polling) é sempre evento.
 */
final class WatchLoop
{
    /** Tentativas totais de análise quando a fonte muda no meio dela. */
    public const MAX_SOURCE_CHANGE_ATTEMPTS = 3;

    private Watcher $watcher;
    private bool $started = false;

    /**
     * @param \Closure(): Watcher $fallbackToPolling cria o PollingWatcher que substitui o nativo degradado
     * @param \Closure(): array<string, mixed> $analyze reanalisa o projeto e devolve o evento `change` (lança em falha)
     * @param \Closure(array<string, mixed>): void $emit
     * @param (\Closure(int): void)|null $sleep
     */
    public function __construct(
        Watcher $watcher,
        private readonly \Closure $fallbackToPolling,
        private readonly \Closure $analyze,
        private readonly \Closure $emit,
        private readonly int $interval,
        private readonly string $requestedMode,
        private readonly ?string $factoryFallbackReason = null,
        private readonly ?\Closure $sleep = null,
    ) {
        $this->watcher = $watcher;
    }

    /**
     * Anuncia o watcher escolhido. Se ele já nasceu degradado (ex.: ENOSPC ao
     * registrar os diretórios), anuncia o polling que o substituiu e o motivo.
     */
    public function start(): void
    {
        $this->started = true;
        $degradation = $this->handleSignals();

        if ($degradation !== null) {
            return;
        }

        $event = ['event' => 'watcher', 'mode' => $this->requestedMode, 'selected' => $this->watcher->type()];
        if ($this->factoryFallbackReason !== null) {
            $event['reason'] = 'watcher_init_failed';
            $event['detail'] = $this->factoryFallbackReason;
        }
        ($this->emit)($event);
    }

    public function run(): never
    {
        if (!$this->started) {
            $this->start();
        }

        while (true) {
            $this->tick();
        }
    }

    /**
     * Uma volta do laço: espera, trata sinais do watcher e reanalisa se preciso.
     */
    public function tick(): void
    {
        try {
            $changed = $this->watcher->waitForChange($this->interval);
        } catch (\Throwable $error) {
            $this->emitError($error);
            $this->pause();
            return;
        }

        // Troca de watcher no meio da sessão: eventos podem ter sido perdidos, então reanalisa.
        $degraded = $this->handleSignals() !== null;

        if ($changed || $degraded) {
            $this->analyzeWithRetry();
        }
    }

    public function watcher(): Watcher
    {
        return $this->watcher;
    }

    /**
     * @return array<string, mixed>|null o sinal de degradação tratado, se houve
     */
    private function handleSignals(): ?array
    {
        $degradation = null;
        foreach ($this->watcher->drainSignals() as $signal) {
            if ($signal['kind'] === 'directory_removed') {
                ($this->emit)(['event' => 'warning'] + array_diff_key($signal, ['kind' => true]));
                continue;
            }

            $degradation ??= $signal;
        }

        if ($degradation === null) {
            return null;
        }

        $this->watcher = ($this->fallbackToPolling)();
        ($this->emit)(array_filter([
            'event' => 'watcher',
            'mode' => $this->requestedMode,
            'selected' => $this->watcher->type(),
            'reason' => $degradation['reason'],
            'directory' => $degradation['directory'] ?? null,
            'detail' => $degradation['detail'] ?? null,
        ], static fn(mixed $value): bool => $value !== null));

        return $degradation;
    }

    private function analyzeWithRetry(): void
    {
        for ($attempt = 1; $attempt <= self::MAX_SOURCE_CHANGE_ATTEMPTS; $attempt++) {
            try {
                ($this->emit)(($this->analyze)());
                return;
            } catch (SourcesChangedDuringAnalysisException $error) {
                if ($attempt === self::MAX_SOURCE_CHANGE_ATTEMPTS) {
                    ($this->emit)([
                        'event' => 'error',
                        'reason' => 'sources_changed',
                        'attempts' => $attempt,
                        'message' => $error->getMessage(),
                    ]);
                    return;
                }

                // Sem espera: a reanálise já é o custo.
                ($this->emit)(['event' => 'retry', 'reason' => 'sources_changed', 'attempt' => $attempt + 1]);
            } catch (\Throwable $error) {
                $this->emitError($error);
                return;
            }
        }
    }

    private function emitError(\Throwable $error): void
    {
        ($this->emit)([
            'event' => 'error',
            'message' => $error->getMessage(),
            'class' => $error::class,
        ]);
    }

    private function pause(): void
    {
        // Evita laço quente quando o erro se repete a cada volta.
        $this->sleep !== null ? ($this->sleep)($this->interval) : sleep($this->interval);
    }
}
