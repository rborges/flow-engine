<?php

declare(strict_types=1);

namespace FlowEngine\Application\DTO;

/*
 * Backward-compatible name. SymbolDTO moved to FlowEngine\Domain\Flow because the domain's
 * SymbolIndex depends on it; this alias keeps the old class name loadable.
 *
 * @deprecated Use \FlowEngine\Domain\Flow\SymbolDTO.
 */
class_alias(\FlowEngine\Domain\Flow\SymbolDTO::class, SymbolDTO::class);
