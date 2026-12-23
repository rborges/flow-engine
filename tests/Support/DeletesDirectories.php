<?php

namespace Tests\Support;

use RuntimeException;

trait DeletesDirectories
{
    private function deleteDirectory(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $current = $path . DIRECTORY_SEPARATOR . $item;
            if (is_link($current)) {
                // On Windows a link to a directory is removed with rmdir, not unlink. Neither follows the link.
                if (!@unlink($current) && !@rmdir($current)) {
                    throw new RuntimeException("Cannot delete link: {$current}");
                }
                continue;
            }

            if (is_dir($current)) {
                $this->deleteDirectory($current);
                continue;
            }

            if (!unlink($current)) {
                throw new RuntimeException("Cannot delete file: {$current}");
            }
        }

        @rmdir($path);
    }
}
