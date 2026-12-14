<?php

namespace FlowEngine\Infrastructure\Repository;

/**
 * As fontes do projeto mudaram enquanto a análise rodava: publicar o grafo
 * produzido seria publicar um grafo velho. Quem consome (ex.: `watch`) pode
 * reanalisar; os demais comandos tratam como erro comum.
 */
final class SourcesChangedDuringAnalysisException extends \RuntimeException
{
    public static function duringAnalysis(): self
    {
        return new self('Project sources changed during analysis; retry to avoid publishing a stale graph');
    }

    public static function beforeCachePublication(): self
    {
        return new self('Project sources changed before flow cache publication');
    }
}
