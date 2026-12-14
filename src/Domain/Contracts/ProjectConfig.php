<?php

namespace FlowEngine\Domain\Contracts;

interface ProjectConfig
{
    public function version(): string;
    public function rootPath(): string;

    public function scanInclude(): array;
    public function scanExclude(): array;
    public function scanExtensions(): array;

    public function contextType(): string;
    public function autoloadPath(): ?string;

    /** @return array<int, array{match:string, visibility:string}> */
    public function nodeVisibilityRules(): array;

    /** @return string public|hidden */
    public function defaultNodeVisibility(): string;

    /** @return array<string, string[]> Layer name => namespace prefixes */
    public function architectureLayers(): array;

    /** @return float Fraction (0-1) of Unknown nodes above which architecture coverage is flagged; default 0.5 */
    public function architectureUnknownThreshold(): float;

    /** @return string|null Aviso quando architecture.unknownThreshold e invalido (e o padrao foi usado) */
    public function architectureUnknownThresholdWarning(): ?string;

    public function livewireNamespace(): string;

    /** @return string[] Custom class/method name patterns that are never orphans */
    public function entrypointPatterns(): array;

    /** @return array<int, mixed> Raw `entrypoints.externalCallers`: routes or node ids called by other systems */
    public function externalCallers(): array;

    /** @return int|null Max labeled snapshots to keep; null = unlimited */
    public function snapshotRetention(): ?int;

    /** @return array<string, mixed> Flutter-specific optional configuration */
    public function flutterConfig(): array;

    /** @return bool `includeTests`: also parse the test roots, only to list test callers apart; default false */
    public function includeTests(): bool;
}
