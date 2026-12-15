<?php

namespace FlowEngine\Infrastructure\Cache;

final class AnalysisSignature
{
    /** @var string[]|null Engine source fingerprints, taken once per process; see isolate() for a source that changes later. */
    private static ?array $sourceFingerprints = null;
    private static int $sourceHashCount = 0;
    /** Set when this process runs code that is no longer the one on disk. */
    private static ?string $isolation = null;

    public static function compute(string $runtimeContext = ''): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, 'runtime-context:' . $runtimeContext);
        if (self::$isolation !== null) {
            hash_update($hash, 'isolated:' . self::$isolation);
        }
        foreach (self::sourceFingerprints() as $fingerprint) {
            hash_update($hash, $fingerprint);
        }

        return hash_final($hash);
    }

    /**
     * From now on the signature belongs to this process only: the source on disk is not the code it
     * loaded, so no other process may accept its cache, nor may it accept theirs.
     */
    public static function isolate(): void
    {
        self::$isolation ??= bin2hex(random_bytes(16));
    }

    /** Engine source files fingerprinted so far in this process. */
    public static function sourceHashCount(): int
    {
        return self::$sourceHashCount;
    }

    /** @return string[] */
    private static function sourceFingerprints(): array
    {
        if (self::$sourceFingerprints !== null) {
            return self::$sourceFingerprints;
        }

        $projectRoot = dirname(__DIR__, 3);
        $files = self::phpFiles($projectRoot . DIRECTORY_SEPARATOR . 'src');

        foreach (['composer.json', 'composer.lock', 'vendor/composer/installed.php'] as $relativePath) {
            $path = $projectRoot . DIRECTORY_SEPARATOR . $relativePath;
            if (is_file($path)) {
                $files[] = $path;
            }
        }

        sort($files);
        $fingerprints = [];
        foreach ($files as $file) {
            $fingerprints[] = ContentFingerprint::file($file);
            self::$sourceHashCount++;
        }

        return self::$sourceFingerprints = $fingerprints;
    }

    /** @return string[] */
    private static function phpFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new \RuntimeException(sprintf('Analysis source directory does not exist: %s', $directory));
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isFile() && strtolower($entry->getExtension()) === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }
}
