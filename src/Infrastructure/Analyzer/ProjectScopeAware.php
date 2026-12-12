<?php

namespace FlowEngine\Infrastructure\Analyzer;

/**
 * A parser that resolves references across project files and must only resolve to files the
 * analysis scanned. The repository hands it the scanned set before parsing.
 */
interface ProjectScopeAware
{
    /**
     * @param string[] $files Absolute paths of every scanned file
     */
    public function restrictToProjectFiles(array $files): void;
}
