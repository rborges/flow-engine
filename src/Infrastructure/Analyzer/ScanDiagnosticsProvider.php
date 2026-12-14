<?php

namespace FlowEngine\Infrastructure\Analyzer;

interface ScanDiagnosticsProvider
{
    /**
     * @return string[]
     */
    public function scanWarnings(): array;

    /**
     * When the last scan found nothing: source files of a supported language that exist in the
     * project but fell outside the scan scope (extension => count, ignored paths excluded).
     * Empty whenever the scan found files.
     *
     * @return array<string, int>
     */
    public function unscannedSourceFiles(): array;

    /**
     * `scan.include` entries of the last scan that are not a directory under the project root.
     *
     * @return string[]
     */
    public function missingIncludePaths(): array;
}
