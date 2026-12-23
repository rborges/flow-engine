# MCP Server

Flow Engine can run as a Model Context Protocol server over stdio.

The server is local and read-only. It lets an AI client ask for graph facts, context, impact, risk, and lookup results without pasting large reports into chat.

## Run With Docker

Get the image once, at a fixed version (no PHP and no clone needed; to build it on ARM, see [Docker](docker.md)):

```bash
docker pull ghcr.io/rborges/flow-engine:4.49.0
docker tag ghcr.io/rborges/flow-engine:4.49.0 flow-engine
```

Then configure the MCP client, with the path of your project in place of `/home/me/my-app`
(on Windows, `C:/dev/my-app`):

```json
{
  "mcpServers": {
    "flow-engine": {
      "type": "stdio",
      "command": "docker",
      "args": ["run", "--rm", "-i", "-v", "/home/me/my-app:/workspace:ro", "-v", "flow-engine-my-app:/state", "flow-engine", "mcp"]
    }
  }
}
```

- The tools take the path inside the container: `"project": "/workspace"`. To use several projects in one
  server, mount each one in its own folder (`/workspace/api`, `/workspace/web`) and pass that folder.
- `-i` is required: the server talks over stdin and stdout.
- The `flow-engine-my-app` volume keeps the analysis cache. Without it, `--rm` discards the cache and every
  session pays the cold analysis again (minutes on a ~9k-file monorepo; a warm start is seconds). Use one volume
  per project: the state is kept by path, and two projects mounted as `/workspace` would share their snapshots.
- The server works without network: add `"--network", "none"` after `"run"` to enforce it.

To run the container as your user, point the state to a directory that this user can write. The image keeps
its state in `/state`, which belongs to root, so `--user` alone fails with `Failed to create state directory`:

```bash
mkdir -p "$HOME/.cache/flow-engine/my-app"
docker run --rm -i --user "$(id -u):$(id -g)" -e FLOW_ENGINE_STATE_DIR=/srv/fe-state \
  -v "$HOME/.cache/flow-engine/my-app:/srv/fe-state" -v "$PWD:/workspace:ro" flow-engine mcp
```

## Run From Source

Windows PowerShell:

```powershell
$env:FLOW_ENGINE_BIN = "$PWD\bin\engine.php"
php .\bin\engine.php mcp
```

Linux/macOS:

```bash
export FLOW_ENGINE_BIN="$PWD/bin/engine.php"
php bin/engine.php mcp
```

For most MCP clients, configure:

- Command: `php`
- Arguments: path to `bin/engine.php`, then `mcp`

The repository includes `.mcp.json`:

```json
{
  "mcpServers": {
    "flow-engine": {
      "type": "stdio",
      "command": "php",
      "args": ["${FLOW_ENGINE_BIN}", "mcp"]
    }
  }
}
```

## First Call, Progress And Shutdown

- The first call on a project (or after files change) analyzes the whole project. While it runs the
  server writes `flow-engine: analysis: parsing files N/TOTAL` lines to STDERR (at most one every 2 s).
  If the client sends `_meta.progressToken` in `tools/call`, the server also sends the same data as
  `notifications/progress` (`progress`, `total`, `message`). STDOUT carries only JSON-RPC.
- The server exits on STDIN EOF (read only between requests, not in the middle of a call), when its parent process goes away, and on SIGTERM/SIGINT, including in the
  middle of an analysis (needs `ext-pcntl`, which the official `composer` image and the Flow Engine image do not ship; there,
  stop the container with `docker kill`).
- If the engine's `src/` changed on disk after the server started (update, branch switch), each `tools/call`
  answer gets a second text block asking to restart the server. The first block is unchanged, and the
  notice is outside `max_chars`. From then on the server keeps its analyses out of the shared cache, so a
  restarted server does not reuse them.
- `flow_lookup` with `targetType: node` takes a method id (`Class::method`). A class id (what `flow_find`
  returns for `type: class`) is rejected with an error that lists the class's methods.

## Approximate Node Targets

`flow_impact`, `flow_risk` and `flow_lookup` (single `target` with `targetType` `node` or `entrypoint`,
project scope) accept a node target that is not an exact id, such as `build`, `UserService.build` or
`UserService::build`. An exact id behaves as before, with no extra field. Otherwise the target is matched
against every node id with the `flow_find` ranking (exact name, prefix, substring of the raw or decoded id,
then the match that ignores separators and case), and only the best rank counts:

- One node at the best rank: the tool runs on it and the payload adds
  `resolvedTarget: {"query": "UserService.build", "id": "App\\Services\\UserService::build", "match": "collapsed"}`
  (`match` is `exact`, `prefix`, `substring` or `collapsed`). A `format: diagram` lookup gets a note line instead.
- Several nodes at the best rank: the call fails (`isError: true`) with a JSON body
  `{"kind": "node_target_unresolved", "query": ..., "match": ..., "ambiguous": [ids, up to 20], "ambiguousTotal": N, "hint": ...}`.
- No match: the call fails with `{"kind": "node_target_unresolved", "query": ..., "didYouMean": [ids, up to 5], "hint": ...}`,
  where `didYouMean` lists nodes whose method or class name is a near spelling of the target (possibly empty).

A class id passed to `flow_lookup` keeps the error above. Batch lookups (`targets`), catalog scope,
`flow_refactor_plan` and the CLI still require the exact id.

## Available Tools

| Tool | Purpose |
| --- | --- |
| `flow_map` | Structural map of the project: areas, entrypoints, languages. Single-project maps also carry `parseDiagnostics` (declarations the parser saw and did not turn into nodes). |
| `flow_find` | Find nodes by name substring when the exact ID is unknown. The match is tolerant: it also tries the decoded ID and ignores separators and case. `type: literal` searches string literals instead (see below). |
| `flow_lookup` | Focused details for a node, area, or entrypoint. |
| `flow_context` | Compact, AI-ready context for the project or an area. |
| `flow_impact` | Change impact (affected nodes) for a target node (exact or [approximate](#approximate-node-targets) id). |
| `flow_risk` | Deterministic risk score for a target node (exact or [approximate](#approximate-node-targets) id). |
| `flow_refactor_plan` | Graph-backed refactor plan for a target node. |
| `flow_infra_map` | Infrastructure map for Docker, scripts, and config-heavy repositories. |

All tools are local and read-only.

Code-analysis project tools validate the local content cache and refresh it automatically before building a
response. When source files or `flow-engine.json` changed, the response reports what triggered the refresh; no second tool
call is required. Ignored unreadable directories are pruned, while unreadable directories in the
active source scope are returned as explicit warnings. Every code-analysis project tool propagates analysis
warnings, including cache corruption and duplicate node IDs; Markdown tools render them before the
result and JSON tools return them in `warnings`. `flow_infra_map` remains independent of source
analysis configuration so Docker, proxy, web, scripts, and file inventory stay available when code
configuration is invalid or a source root is unreadable. Invalid source configuration is reported as
a non-blocking warning in the infrastructure response.

In the `scripts` section, a file whose name contains `crontab` (`kind: "cron"`) carries `cronEntries`,
one per schedule line (comments and `VAR=value` lines are skipped):

| Field | Notes |
|---|---|
| `line` | 1-based line in the file |
| `schedule` | raw schedule: the five fields (`*/15 2-4 * * 1-5`) or a macro (`@daily`, `@reboot`, ...) |
| `fields` | `minute`, `hour`, `dayOfMonth`, `month`, `dayOfWeek`; `null` for a macro |
| `command` | the rest of the line, as written |
| `resolvedPath` | the first `.sh`, `.py`, `.php` or `artisan` of the command that exists in the project, relative to its root; an absolute path matches by its longest suffix under the root (`/opt/app/scripts/backup.sh` → `scripts/backup.sh`); `null` otherwise |
| `resolvedNode` | `script:<resolvedPath>` when it is a `.sh` script of the same map, else `null` |

Each `resolvedNode` also gets an edge `{from: "script:<crontab>", to, type: "schedules_script", source, schedule}`,
and `summary.cronEntryCount` counts the entries. A user column (system crontab, `cron.d`) is left in
`command`. Laravel `$schedule->command(...)` is not read.

## Searching String Literals

`flow_find` with `type: literal` searches string literals instead of names, for data-driven code where the
behaviour hangs on rule ids, keys or event names (`query: "order.created"`). It is opt-in: the default
`flow_find` (no `type`) never returns literals. The term is a case-insensitive substring of at least 3
characters; a shorter term is an error. The files of the project's scan scope are read at query time, nothing
is stored in the graph or cache. Comments, PHP docblocks and Python docstrings are excluded; in a template
literal (`` `a ${b}` ``) the interpolated code is not part of the literal.

```json
{"kind": "literal_find", "query": "order.created", "type": "literal", "truncated": false,
 "matches": [{"file": "/repo/src/bus.ts", "line": 4, "node": "typescript:bus::emit", "literal": "order.created"}]}
```

| Field | Notes |
|---|---|
| `file`, `line` | file as scanned and the line of the term (1-based) |
| `node` | node whose line span contains the literal; outside any node, the file node of procedural PHP (`file:...`) or `null`. Python nodes have no end line, so the node is the last one declared before the literal |
| `literal` | literal text, cut at 120 characters; bytes that are not valid UTF-8 (a Latin-1 source, for example) come out as `?` |

`limit` caps the matches (default 10, max 50) and `truncated` says more exist; matches come in file path and
line order. `queries` returns a `literal_find_batch` with one result per term. PHP is read through the AST
(a file that does not parse is skipped); Python, TypeScript/JavaScript, Go and Dart through the comment and
string scanner of the AppMap detectors. Other extensions are not searched.

## Reports That Were Not Evaluated

The architecture section of `flow_context` says `Status: NOT EVALUATED (<reason>)` when no node maps to a layer, instead of "Clean", and adds coverage and warnings when many nodes are `Unknown`. The orphan section shows `Status: no_entrypoints` with a next step when no entrypoint was detected (nothing is `safeToRemove`), or `Status: empty` when no node was analyzed, and an atypical-rate warning when more than 30% of the nodes are candidates. The complexity section prints `not computed` for averages and extremes when no node was measured and lists the unmeasured nodes per language. The same fields (`status`, `reason`, `coverage`, `warnings`, `notComputed`) appear in the CLI and HTTP JSON; see [analysis tools](analysis-tools.md).

## Caller Evidence

`fanIn` is the number of `resolved` callers, a proven minimum. `flow_impact`, `flow_risk` and `flow_lookup` (node and entrypoint targets) add `fanInIsLowerBound` (boolean), `inferredCallers` (node IDs) and `possibleCallers` (up to 20 items with `fromNodeId`, `file`, `line` and `receiver`) with `possibleCallersTotal`. Treat a `true` `fanInIsLowerBound` as "do not conclude this method is unused or safe to change". `flow_map` adds `project.callResolution` with `resolved`, `inferred`, `unresolved`, `unresolvedTracked`, `unresolvedRatio` and, for multi-language projects, `byLanguage` (catalog maps carry one `callResolution` per entry of `structure.services`). PHP, Python, TypeScript, JavaScript and Go record unresolved calls: for the other languages (Dart) `unresolvedTracked` is `false` and `unresolvedRatio` is `null` (not `0`), meaning "unknown", not "all resolved". See [concepts](concepts.md#edge).

<a id="test-callers"></a>With `includeTests: true` in `flow-engine.json`, `flow_impact` adds `productionCallers` (the same list as `upstream`) and `testCallers`: ids of nodes from the root `tests`/`test` folders with a proven edge to the target, for example `["Tests\\Domain\\OrderTest::testTotal"]`. Test callers stay out of `upstream`, `fanIn`, `blastRadius` and the risk score, and out of orphans and hotspots, so production metrics do not change with the option. Both fields are absent when the option is off. Covered and tested for PHP and Python; any language whose calls the engine resolves across files (TypeScript/JavaScript included) uses the same path. Go `_test.go` files and colocated `*.spec.ts`/`*.test.ts` inside `scan.include` are already scanned as production code. See [configuration](configuration.md#optional).

`flow_impact` of a node that is the target of an `event_listener` edge (a Laravel listener reached by an event dispatch) adds `siblingListeners`: for each event the node listens to, `{"event": "App\\Events\\OrderPaid", "order": 1, "listeners": [{"nodeId": "...", "order": 2}, ...]}`, where `order` is the 1-based registration order of that listener among all listeners of the event and `listeners` are the others. The dispatching method appears in `inferredCallers`. The field is absent for nodes that are not event listeners. Only events with a dispatch site in the analyzed code have edges. See [concepts](concepts.md#event-listener-edges).

`flow_impact` of a PHP method that implements an interface or abstract method lists, in `inferredCallers`, the methods that call the declaration (`via_interface` edges); a call on a concrete method is not listed for its overrides. See [concepts](concepts.md#polymorphic-call-edges).

`flow_map` warns when a `composer.json` `autoload.psr-4` root exists but is outside `scan.include` (or excluded), naming the namespace, the directory and the fix: `composer.json maps namespace Legacy\\ to 'application', which is outside scan.include (src): its classes are missing from the graph. Add 'application' to scan.include in flow-engine.json.`

## Parse Coverage

`flow_map` over a single project returns `parseDiagnostics`: `{"total": N, "items": [{"file", "line", "text"}, ...]}`
with the first 20 items. Each item is a line that starts a declaration (`def`/`async def`/`class` in Python,
`function`/`class` in TypeScript and JavaScript) which the parser saw but did not turn into a node, for example
an anonymous `export default class {}` or a generator `function* gen() {}`. The graph has no node there, so a missing symbol in `flow_find` or `flow_lookup`
may be a parser gap, not an absent symbol. `total: 0` means every declaration the parser looked at became a node.
Go, Dart and PHP do not report diagnostics yet, and catalog maps do not carry the field. A graph with zero nodes
over a project that has source files adds the warning `0 nodes from N source files; check context.type/scan.include`.
When no `scan.include` entry exists the warning is `scan.include path not found: '<path>' (under <root>); nothing was
scanned ...`, and when the entries hold no source file it is `0 source files scanned (scan.include: ...; scan.extensions: ...)`.

## Response Budget

Every tool accepts two optional arguments that cap the size of the text it returns, whatever the payload type
(JSON, Markdown, Mermaid or plain text). The tool-specific size options (`mode: summary` in the map tools, `minimal`
in `flow_context`, `limit` in the search tools) keep working and are applied first.

| Argument | Notes |
|---|---|
| `max_chars` | Maximum length of the returned text, in characters (Unicode code points, never a split multibyte character). Minimum `512`; a lower value is rejected with `max_chars must be at least 512.` |
| `offset` | Character offset into the full result. Only valid with `max_chars` (`offset requires max_chars.` otherwise). |
| `expect_hash` | `originalHash` of the result the window must come from. Only valid with `max_chars` and `offset` (`expect_hash requires max_chars and offset.` otherwise). |

Without `max_chars` the response is exactly what it was before. With `max_chars` and a result that fits, the result
comes back unchanged. A result that does not fit comes back as a JSON envelope that always fits:

```json
{"truncated": true, "maxChars": 2000, "originalChars": 48211, "originalHash": "9f2c4e1ab0d37c55",
 "format": "json", "continuation": {"arguments": {"max_chars": 2000, "offset": 0, "expect_hash": "9f2c4e1ab0d37c55"}},
 "digest": {"kind": "project_map", "nodes": [{"id": "App\\Http\\OrderController::store"}], "nodesOmitted": 311},
 "omitted": {"items": 311, "keys": 0, "stringsShortened": 0, "containersCollapsed": 0}}
```

- `format` is `json` (the result is a JSON object or array), `markdown` (it has a heading or a code fence) or `text`.
- JSON digest: the top-level keys are all kept; long lists keep their first items and a sibling `<key>Omitted` counts
  the rest (`{"omittedItems": n}` is appended inside a list that is not under a key); nested objects with many keys
  keep the first ones plus `omittedKeys`; a shortened string ends with `… [+N chars]`; a container below the depth
  limit becomes `"[list of N items collapsed]"` or `"{object with N keys collapsed}"`. `omitted` totals what was cut.
  The digest gets coarser until it fits; when even the coarsest does not fit, `digest` is `null`.
- Markdown and text digest: `{"head", "lineCut", "linesShown", "linesOmitted", "charsOmitted"}`. `head` is an exact
  prefix of the result cut at a line boundary; only when the first line alone does not fit it is cut inside the line,
  with `lineCut: true` and `linesShown: 0`.
- Errors honour the budget too. A JSON error (an ambiguous or unknown `node`/`target`, for example) stays valid JSON:
  its lists keep their first items and a sibling `<key>Omitted` counts the rest (`ambiguousOmitted`,
  `didYouMeanOmitted`), then long strings are shortened with `…`; if even that does not fit, only
  `{"kind", "errorTruncated": true, "originalChars"}` remains. Any other longer error message ends with
  `… [error message truncated: N chars omitted]`.

To read the full result, call the same tool with the same arguments plus `continuation.arguments`. Each call returns
a raw window of the result, as a JSON envelope that fits `max_chars`:

```json
{"truncated": true, "maxChars": 2000, "originalChars": 48211, "originalHash": "9f2c4e1ab0d37c55",
 "offset": 0, "chunk": "{\"kind\":\"project_map\", ...", "continuation": {"arguments": {"max_chars": 2000, "offset": 1873, "expect_hash": "9f2c4e1ab0d37c55"}}}
```

Concatenating the `chunk` values until `continuation` is `null` gives back the original text exactly. The server keeps
no state: each call recomputes the result and slices it. `continuation.arguments` carries the `originalHash` of the
first result as `expect_hash`; when the recomputed result has another hash, the call fails with
`The output changed since the first window (...): restart from offset 0 with expect_hash <new hash>.` instead of
returning a window that would not join the earlier ones. The timestamps in a result (`analysisTimestamp` of
`flow_map`, `Generated:` of a `flow_lookup` diagram) are the time of the analysis, that is when the cached flow was
built, so windows read over the same cache have the same hash; a change in the project between windows makes the
cache rebuild and the reading start again. The catalog scope has no single cached flow: its `analysisTimestamp` is the
time of the call, so a catalog reading that crosses a second boundary starts again. `truncated` is `false` only for a window that holds the
whole result. Invalid UTF-8 in a result is replaced by U+FFFD inside the envelope.

## Tool Annotations

Every tool declares the standard [MCP tool annotations](https://modelcontextprotocol.io/specification/2025-03-26/server/tools#tool-annotations)
in `tools/list`: `readOnlyHint: true`, `destructiveHint: false`,
`idempotentHint: true`, `openWorldHint: false`. The engine analyzes code
without mutating the target project, so clients can rely on these hints for
permission decisions.

This matters in Claude Code plan mode: MCP tools that do not declare
`readOnlyHint` are hard-blocked there ("Cannot call ... while in plan mode"),
even when a `permissions.allow` rule matches the tool. With the annotations in
place, plan mode falls back to the regular permission flow, where a
server-level allow rule such as `mcp__flow-engine` removes the prompts.

## Claude Code Permissions

Every Flow Engine MCP tool is read-only, so you may prefer to pre-approve the
whole server instead of confirming each call.

In Claude Code, add a server-level allow rule to the project's
`.claude/settings.json`, or to `~/.claude/settings.json` to apply it to every
project:

```json
{
  "permissions": {
    "allow": ["mcp__flow-engine"]
  }
}
```

The rule `mcp__flow-engine` matches all tools from the server;
`mcp__flow-engine__*` is an equivalent wildcard form. To allow a single tool
instead, use the full tool name, for example `mcp__flow-engine__flow_map`.
See the [Claude Code permissions reference](https://code.claude.com/docs/en/permissions#mcp)
for the rule syntax.

Note that the tools accept arbitrary local paths in their `project` argument,
not just the current repository. A user-wide allow rule therefore lets any
Claude Code session analyze any readable source tree without a prompt. If you
work with untrusted repositories, prefer the per-project rule.

Known limitation: Claude Code plan mode hard-blocks MCP tools that do not
declare `readOnlyHint` in their `tools/list` annotations ("Cannot call ...
while in plan mode"), even when an allow rule matches, and this also applies
to subagents spawned from a plan mode session. Flow Engine releases that
include [#7](https://github.com/rborges/flow-engine/pull/7) declare the
read-only annotations on every tool, so plan mode falls back to the regular
permission flow and the allow rules above apply — verified on Claude Code
2.1.212 for the main agent and for Agent/Task subagents in both normal and
plan mode. On older Flow Engine releases, interactive plan mode escalates each
call to a manual approval prompt, and non-interactive (`-p`) runs deny it
outright; approve each call, run the tools outside plan mode, or upgrade.
Older Claude Code versions also had reports of subagents not
inheriting allow rules at all
([anthropics/claude-code#5465](https://github.com/anthropics/claude-code/issues/5465),
[anthropics/claude-code#14714](https://github.com/anthropics/claude-code/issues/14714));
if subagent calls still prompt for you, update Claude Code before changing
permission rules.

## Recommended AI Workflow

1. Call `flow_map` to understand project shape.
2. Call `flow_find` when the exact node ID is unknown.
3. Call `flow_lookup` for focused context.
4. Call `flow_context`, `flow_impact`, or `flow_risk` for targeted analysis.
5. Call `flow_refactor_plan` for a graph-backed refactor plan, and `flow_infra_map` for Docker, script, or config-heavy repositories.

## Example System Prompt

Use a prompt like this in an MCP-compatible AI client when you want the assistant to rely on Flow Engine facts before proposing code changes:

```text
You are working in a repository that has Flow Engine available through MCP.

Before making architectural, refactoring, or debugging recommendations, use the
Flow Engine tools to inspect the codebase. Prefer deterministic graph facts over
guessing from filenames.

Workflow:
- Start with flow_map to understand the project structure.
- Use flow_infra_map when the repository is mostly Docker, scripts, static files,
  proxy config, or other infrastructure rather than application code.
- Use flow_find when you need the exact node ID for a class, method, function,
  route, command, or module.
- `flow_find` matches the readable name as well as the encoded ID, and ignores
  separators and case: `user.service` finds `typescript:src.user%2Eservice.UserService::getUser`,
  and `verify-integrity`, `verify_integrity` and `verifyIntegrity` find the same node. The ID it
  returns is always the encoded one; pass that to the other tools.
  Matches come best first, so `limit` cuts the worst: an exact ID or name, then a prefix, then
  a substring of the raw or decoded text, and last the match that ignores separators and case
  (`a.b` finds `a.b` before `a.b.c`, `x.a.b.thing` and `xab`). Within the same quality the order is the graph's.
- `flow_find` returns `didYouMean` suggestions when a valid `type` filter hides
  matches from another searchable type. For example, `type=method` with a class
  name can suggest the class result instead of returning only an empty list.
- Use flow_lookup for focused details about a specific node.
- Use flow_context when you need compact project context for a task.
- Use flow_impact before recommending changes to a node.
- Use flow_risk before changing highly connected or architecture-sensitive code.

When answering:
- Cite the Flow Engine findings that influenced your recommendation.
- Distinguish facts from assumptions.
- If Flow Engine cannot find enough evidence, say what is missing.
- Do not assume remote services, accounts, telemetry, or API keys are available.
- Keep recommendations local-first and compatible with the existing codebase.
```

For smaller tasks, the assistant can use only `flow_find` and `flow_lookup`.
For refactors or architecture work, it should usually combine `flow_map`, `flow_impact`,
and `flow_risk`.

## Notes

- Core MCP tools work without an LLM provider key.
- The MCP server reads local project files through Flow Engine.
- Keep machine-specific paths in local MCP client settings, not in committed files.
