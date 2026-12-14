<?php

namespace FlowEngine\Infrastructure\Cache;

final class AnalysisSignature
{
    /** @var string[]|null Engine source fingerprints; the engine code does not change while the process runs. */
    private static ?array $sourceFingerprints = null;
    private static int $sourceHashCount = 0;

    public static function compute(string $runtimeContext = ''): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, 'runtime-context:' . $runtimeContext);
        foreach (self::sourceFingerprints() as $fingerprint) {
            hash_update($hash, $fingerprint);
        }

        return hash_final($hash);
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
