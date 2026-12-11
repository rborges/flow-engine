<?php

namespace FlowEngine\Console;

class ConsoleIO
{
    private bool $hasErrors = false;

    /** @var (\Closure(): string[])|null */
    private ?\Closure $analysisWarnings = null;

    /** @var array<string, true> warnings já entregues dentro de um JSON */
    private array $deliveredInJson = [];

    public function info(string $message): void
    {
        echo "[INFO] {$message}\n";
    }

    public function error(string $message): void
    {
        $this->hasErrors = true;
        fwrite(STDERR, "[ERROR] {$message}\n");
    }

    /**
     * @param bool $acceptsWarnings false para saída com schema publicado e raiz fechada
     *        (`appmap`): nenhum campo extra entra; os warnings pendentes seguem para stderr
     *        em `flushAnalysisWarnings()`.
     */
    public function json(array $data, bool $acceptsWarnings = true): void
    {
        echo json_encode($acceptsWarnings ? $this->withAnalysisWarnings($data) : $data, JSON_PRETTY_PRINT) . "\n";
    }

    public function hasErrors(): bool
    {
        return $this->hasErrors;
    }

    /**
     * Fonte dos warnings de análise (a mesma lista que o MCP devolve). Quem cria o IO
     * liga uma vez; nenhum comando precisa saber que ela existe.
     *
     * @param \Closure(): string[] $source
     */
    public function useAnalysisWarnings(\Closure $source): void
    {
        $this->analysisWarnings = $source;
    }

    /**
     * Saída em texto/markdown (e JSON que não aceita campo extra): o que ainda não foi
     * entregue vai para stderr, uma linha por warning, com prefixo `WARNING:`.
     */
    public function flushAnalysisWarnings(): void
    {
        foreach ($this->pendingAnalysisWarnings() as $warning) {
            if (isset($this->deliveredInJson[$warning])) {
                continue;
            }
            fwrite(STDERR, 'WARNING: ' . str_replace(["\r", "\n"], ' ', $warning) . "\n");
            $this->deliveredInJson[$warning] = true;
        }
    }

    /**
     * Junta os warnings de análise ao campo `warnings` do JSON. Só quando há algum:
     * sem warnings o contrato de saída não muda.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function withAnalysisWarnings(array $data): array
    {
        $pending = $this->pendingAnalysisWarnings();
        if ($pending === [] || array_is_list($data)) {
            return $data;
        }

        $existing = $data['warnings'] ?? [];
        if (!is_array($existing) || !array_is_list($existing)) {
            return $data;
        }

        foreach ($pending as $warning) {
            if (!in_array($warning, $existing, true)) {
                $existing[] = $warning;
            }
            $this->deliveredInJson[$warning] = true;
        }
        $data['warnings'] = $existing;

        return $data;
    }

    /** @return string[] */
    private function pendingAnalysisWarnings(): array
    {
        return $this->analysisWarnings === null ? [] : array_values(($this->analysisWarnings)());
    }
}
