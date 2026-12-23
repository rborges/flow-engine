<?php

// The engine runs from its own clone (or the Docker image) or as a package in the vendor/ of another project.
foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;

        return;
    }
}

fwrite(STDERR, "Flow Engine: dependencies not found. Run `composer install`.\n");
exit(1);
