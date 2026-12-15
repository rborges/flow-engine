<?php

namespace FlowEngine\Application\MCP;

/** Tells whether the engine's PHP files changed since the server started. */
final class EngineSourceWatch
{
    /** @var array<string, string> */
    private readonly array $initial;

    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory)) {
            throw new \RuntimeException(sprintf('Engine source directory does not exist: %s', $directory));
        }
        $this->initial = $this->snapshot();
    }

    public static function ofEngine(): self
    {
        return new self(dirname(__DIR__, 2));
    }

    public function changed(): bool
    {
        return $this->snapshot() !== $this->initial;
    }

    /** @return array<string, string> file => modification time and size */
    private function snapshot(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        clearstatcache();
        $files = [];
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($entries as $entry) {
                if ($entry->getExtension() === 'php') {
                    $files[$entry->getPathname()] = $entry->getMTime() . ':' . $entry->getSize();
                }
            }
        } catch (\RuntimeException) {
            // A file removed during the walk (a checkout in progress) is already a change.
            $files['?'] = 'unreadable';
        }
        ksort($files);

        return $files;
    }
}
