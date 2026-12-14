<?php

namespace FlowEngine\Application\DTO;

/**
 * DTO readonly com relatorio de complexidade ciclomatica.
 *
 * @api
 */
final readonly class ComplexityReportDTO
{
    /**
     * @param int $totalMethods Total de metodos analisados
     * @param float|null $avgComplexity Media de complexidade (null quando nenhum no foi calculado)
     * @param int|null $maxComplexity Maior complexidade encontrada (null quando nenhum no foi calculado)
     * @param int|null $minComplexity Menor complexidade encontrada (null quando nenhum no foi calculado)
     * @param array<string, int> $byLevel Contagem por nivel (so nos calculados)
     * @param array<int, array<string, mixed>> $complexMethods Metodos complexos
     * @param array<string, int> $notComputed Nos sem complexidade calculada por linguagem (fora de medias, maximos e niveis)
     */
    public function __construct(
        public int $totalMethods,
        public ?float $avgComplexity,
        public ?int $maxComplexity,
        public ?int $minComplexity,
        public array $byLevel,
        public array $complexMethods,
        public array $notComputed = []
    ) {
    }

    /**
     * Serializa para array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'totalMethods' => $this->totalMethods,
            'avgComplexity' => $this->avgComplexity,
            'maxComplexity' => $this->maxComplexity,
            'minComplexity' => $this->minComplexity,
            'byLevel' => $this->byLevel,
            'complexMethods' => $this->complexMethods,
            'notComputed' => $this->notComputed,
        ];
    }

    /**
     * Serializa para JSON.
     *
     * @return string
     */
    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }
}
