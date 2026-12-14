<?php

namespace FlowEngine\Application\MCP\Tool;

use FlowEngine\Bootstrap\LanguageSupportCatalog;

/** The MCP tools in tools/list order, wired to their shared collaborators. */
final class McpTools
{
    public const NODE_ID_DESCRIPTION =
        'Node identifier as returned by flow_map or flow_find. PHP uses `Namespace\\Class::method` (no prefix); '
        . 'every other code language prefixes the id, in the form `<lang>:<module.path>[.<Class>]::<member>` '
        . '(e.g. `typescript:user%2Eservice.UserService::getUser`, `python:App.src.sample::a`, `go:main::Hello`, '
        . '`dart:lib.presentation.bloc.library_bloc::module`). Blade templates appear only as edge sources (`blade:...`), '
        . 'not as standalone nodes — do not pass them here. Use flow_find first if you do not know the exact ID.';
    public const APPROXIMATE_TARGET_NOTE =
        ' A target that is not an exact id (`build`, `UserService.build`) is resolved with the flow_find ranking when '
        . 'one node matches best (the payload then carries `resolvedTarget`); otherwise the error lists `ambiguous` ids or `didYouMean`.';

    /**
     * @param \Closure(string, int, int): void $onProgress progress of a cold analysis (phase, done, total)
     * @return McpToolUnit[]
     */
    public static function all(\Closure $onProgress): array
    {
        $languageSupportCatalog = new LanguageSupportCatalog();
        $supportSummary = $languageSupportCatalog->descriptionSummary();
        $arguments = new McpToolArguments();
        $output = new McpToolOutput();
        $projects = new McpProjectLoader($arguments, $onProgress);

        return [
            new FlowMapTool($arguments, $projects, $output, $languageSupportCatalog, $supportSummary),
            new FlowInfraMapTool($arguments, $output),
            new FlowLookupTool($arguments, $projects, $output, $supportSummary),
            new FlowFindTool($arguments, $projects, $output, $supportSummary),
            new FlowContextTool($projects, $output, new MinimalContextMarkdown(), $supportSummary),
            new FlowImpactTool($projects, $output, $supportSummary),
            new FlowRiskTool($projects, $output, $supportSummary),
            new FlowRefactorPlanTool($projects, $output, $supportSummary),
        ];
    }
}
