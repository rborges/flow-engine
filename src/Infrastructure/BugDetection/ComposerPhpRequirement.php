<?php

namespace FlowEngine\Infrastructure\BugDetection;

/** Lowest PHP major version that the `composer.json` nearest to a file allows. */
final class ComposerPhpRequirement
{
    /** @var array<string, bool> directory => requires PHP 8 or later */
    private array $byDirectory = [];

    private readonly string $root;

    public function __construct(string $projectRoot)
    {
        $this->root = $this->normalize($projectRoot);
    }

    public function requiresPhp8(string $file): bool
    {
        return $this->directoryRequiresPhp8($this->normalize(dirname($file)));
    }

    private function directoryRequiresPhp8(string $directory): bool
    {
        if (isset($this->byDirectory[$directory])) {
            return $this->byDirectory[$directory];
        }

        $manifest = $directory . '/composer.json';
        if (is_file($manifest)) {
            $data = json_decode((string) @file_get_contents($manifest), true);
            $constraint = is_array($data) ? ($data['require']['php'] ?? null) : null;
            $result = is_string($constraint) && $this->excludesPhp7($constraint);
        } else {
            $parent = $this->normalize(dirname($directory));
            $insideProject = $directory !== $this->root && str_starts_with($directory, $this->root . '/');
            $result = $insideProject && $this->directoryRequiresPhp8($parent);
        }

        return $this->byDirectory[$directory] = $result;
    }

    /** True when every `||` alternative has a lower bound of 8 or more. */
    private function excludesPhp7(string $constraint): bool
    {
        foreach (preg_split('/\|\|?/', $constraint) ?: [] as $alternative) {
            // `7.4 - 8.3` is `>=7.4 <=8.3`.
            $alternative = (string) preg_replace('/\s+-\s+/', ' <=', $alternative);
            preg_match_all('/(<=|>=|!=|<|>|\^|~|=)?\s*v?(\d+)(?:\.[\dx*]+)*/i', $alternative, $bounds, PREG_SET_ORDER);
            $lower = array_filter(
                $bounds,
                static fn(array $bound): bool => !in_array($bound[1], ['<', '<=', '!='], true) && (int) $bound[2] >= 8
            );
            if ($lower === []) {
                return false;
            }
        }

        return true;
    }

    private function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
