# CLI Commands

Run commands with:

```bash
php bin/engine.php <command> [arguments] [options]
```

On Windows PowerShell, use:

```powershell
php .\bin\engine.php <command> [arguments] [options]
```

In this page, `<path>` is the project you want to analyze. It can be a Windows path such as
`C:\dev\my-app`, a Unix path such as `/home/me/my-app`, or `.` for the current directory.

Most users start with `analyze`, `metrics`, `cycles`, `architecture`, `orphans --audit`,
and `context --minimal`. The other commands are useful when you need a deeper graph lookup,
a local baseline, or integration with AI tooling.

## Setup

- `init <path>`: create `flow-engine.json`. For PHP projects `scan.include` lists the roots of
  `composer.json` `autoload.psr-4` and `autoload.classmap` (existing directories, relative, never
  `vendor`), plus `app`, `application`, `routes` and `config` when they contain PHP, without
  duplicates or folders nested inside another listed folder. Without any of those it falls back to
  `src`, or the project root when there is no `src`. Analysis warns when a `psr-4` root is left out
  of `scan.include` later (see [mcp](mcp.md#caller-evidence)).
- `doctor <path>`: validate configuration.
- `analyze <path>`: build the dependency graph. The JSON carries `parseDiagnostics` (see
  [Parse coverage](#parse-coverage)).

## Analysis

- `metrics <path>`: coupling, fan-in, fan-out, and hotspots.
- `complexity <path>`: complexity findings (PHP, Python, TypeScript and JavaScript; other languages are listed in `notComputed`).
- `cycles <path>`: dependency cycles.
- `architecture <path>`: layer classification and cross-layer dependency findings (`status: not_evaluated` when no node maps to a layer).
- `orphans <path> [--audit]`: orphan candidates and evidence (`status: no_entrypoints` when no entrypoint is detected, `empty` when nothing was analyzed).
- `bugs <path> [--min-score=N] [--type=TYPE] [--include-info] [--format=json|text]`: static bug patterns. JSON by default; INFO findings only with `--include-info` or `--type`.
- `solid <path>`: SOLID findings.
- `patterns <path>`: design pattern detection.
- `entrypoints <path>`: framework and application entrypoints.

## Node Inspection

- `nodes <path>`: list graph nodes. `--portable` gives file paths relative to the project root, with `snippet` null; the flag may come before or after the path.
- `flow <path>`: export nodes and edges.
- `inputs <path> <node>`: show inputs and return type.
- `impact <path> <node>`: change impact: proven callers in `upstream`, and the [possible ones](concepts.md#metrics) in `possibleCallers`.
- `impact-report <path> --node=<node>`: detailed impact report.
- `change-risk <path> --node=<node>`: deterministic risk score.
- `trace <path> --node=<node>`: upstream and downstream dependencies.
- `explain <path> <node>`: visibility and governance explanation.

## AI Context

- `context <path> [--minimal]`: export compact context.
- `context <path> --entrypoint=<node>`: focused context.
- `ask "<question>" <path>`: ask through an optional LLM provider configured with environment variables.
- `interpret <path> --type=<type>`: optional interpretation for graph reports.

## Advanced Local Planning

- `refactor-plan <path> --node=<node>`: graph-backed refactor plan.
- `refactor-safety <path> --node=<node>`: safety assessment.
- `refactor-execute <path> --plan=<label> --step=<N>`: local step guidance.
- `refactor-validate <path> --plan=<label> --step=<N> [--format=json|markdown]`: validate step completion.
- `refactor-pr <path> --plan=<label>`: generate local PR text.
- `remediation-proposals <path>`: generate local remediation proposals.
- `remediation-approve <path> --plan=<label> --id=<proposal_id>`: mark a proposal approved.
- `remediation-status <path> --plan=<label>`: inspect approval status.

When no LLM provider is configured, `refactor-plan` still creates a deterministic
local safety step from graph analysis so `refactor-execute` and
`refactor-validate` remain usable. Optional LLM providers only enrich the plan.

## Diagrams And Maps

- `diagram <path> --view=class|component|c4context`: generate Mermaid diagram source for one project.
- `diagram <path> --view=flowchart --entrypoint=<Class::method>`: generate entry-point flowchart (requires `--entrypoint`).
- `appmap <service-a> <service-b> ...`: build an application map across multiple project paths.
- `appmap --catalog=flow-services.json`: build the application map from a service catalog.
- `appmap <path> --portable`: relative paths and HTTP targets without credentials or query values; accepts a single project. See [Portable output](appmap.md#portable-output).

See [System diagrams](system-diagrams.md) for diagram views, multi-project maps, and catalog usage, and [Application map output](appmap.md) for the `appmap` JSON contract.

## Snapshots And Gates

- `snapshot <path> --save=<label>`: save current reports.
- `snapshot <path> --compare=<label>`: compare with a saved baseline.
- `snapshot <path> --list`: list local snapshots.
- `drift <path> --baseline=<label>`: detect drift from a baseline.
- `cleanup <path> --older-than=<days>`: delete old snapshots.
- `cleanup <path> --keep-last=<N>`: keep the newest snapshots.
- `architecture-gate <path> --baseline=<label> --fail-on=new`: CI-friendly local gate. Exits `1` when the architecture is not evaluated (no node maps to a layer).

For work on Flow Engine itself, `composer gate:baseline` saves `baseline-main` before changes and
`composer gate:pr` compares the finished tree against it.

## Servers And Integrations

- `api <path> [--host=127.0.0.1] [--port=8080]`: start the local read-only HTTP API.
- `mcp`: start the MCP stdio server.
- `watch <path> [analysis] [--interval=2] [--watcher=auto|polling|native]`: rerun the analysis
  on file changes and print one JSON event per line (see [Watch events](#watch-events)).

## Windows Examples

```powershell
php .\bin\engine.php analyze C:\dev\my-app
php .\bin\engine.php metrics C:\dev\my-app
php .\bin\engine.php context C:\dev\my-app --minimal
php .\bin\engine.php snapshot C:\dev\my-app --save=before-refactor
php .\bin\engine.php architecture-gate C:\dev\my-app --baseline=before-refactor --fail-on=new
```

## Linux/macOS Examples

```bash
php bin/engine.php analyze .
php bin/engine.php metrics .
php bin/engine.php context . --minimal
php bin/engine.php snapshot . --save=before-refactor
php bin/engine.php architecture-gate . --baseline=before-refactor --fail-on=new
```

## Output Format

Most analysis commands print JSON or structured text to stdout. You can redirect output to a local file:

```bash
php bin/engine.php context <path> --minimal > flow-context.md
php bin/engine.php diagram <path> --view=class > class-diagram.md
```

## Warnings

Every command that analyzes a project reports the same analysis warnings the MCP tools return
(corrupt cache rebuilt, skipped or unreadable files, duplicate node IDs, a graph with zero
nodes). JSON output gains a `warnings` array, present only when there is at least one. Text and
markdown output keeps stdout untouched and writes one `WARNING: ...` line per warning to stderr.
`bugs` prints its report through its own formatter, so its warnings go to stderr as well. The
`mcp` server is not affected; it attaches warnings per call.

A scan that finds no source file in the configured scope but sees code elsewhere in the project
says so, instead of returning an empty graph:
`0 nodes from 1 source files (found outside the scan scope: 1 .py); check context.type/scan.include.`
The usual cause is a `flow-engine.json` with the wrong `context.type`, `scan.include` or
`scan.extensions`.

A project without `flow-engine.json` is analyzed with the configuration `init` would create, kept in
memory, and a warning says which folders and extensions were used:
``flow-engine.json not found: using the configuration `init` would create (scan.include: app; scan.extensions: py). Run `init` to save and adjust it.``

An empty graph always carries one warning that names the cause. When no `scan.include` entry exists and nothing was
scanned, the warning says
``scan.include path not found: 'src' (under /path/to/project); nothing was scanned. Fix scan.include in flow-engine.json, or run `init` to create one.``
When the entries exist but hold no source file of `scan.extensions`, it says
`0 source files scanned (scan.include: 'src'; scan.extensions: php); the graph is empty. ...`.
A missing entry is also named inside the `0 nodes from N source files` warning. A run whose graph
has nodes stays quiet about missing entries (Flutter's default `integration_test` is often absent).
These are warnings: the command still exits 0, since a non-zero exit is reserved for commands that
fail (invalid arguments, gates, a baseline that cannot be compared).

## Progress and reuse of the analysis

Every command that analyzes a project reuses the graph cached in the state directory by an earlier
run (`analyze` or any other command) while the sources, `flow-engine.json` and the engine are
unchanged; only the derived results (metrics, complexity, orphans, context) are computed again,
in time roughly linear in the graph (`complexity` reads each PHP source once more). A cold analysis that takes longer than 2 s writes the same lines as
the MCP server to stderr, at most one every 2 s: `flow-engine: analysis: parsing files N/TOTAL`,
then `flow-engine: analysis: parsed N files, building graph`. Stdout is untouched, so JSON output
stays parseable. A warm start or a short analysis prints nothing. `FLOW_ENGINE_PROGRESS=0` turns
the lines off.

## Parse coverage

`analyze` and `nodes` (and `flow_map` over MCP) add `parseDiagnostics`:
`{"total": N, "items": [{"file", "line", "text"}, ...]}`, with the first 20 items. Each item is a
line that starts a declaration (`def`/`async def`/`class` in Python; `function`/`class`, also
`export`, `export default`, `abstract`, `async`, in TypeScript and JavaScript) that the parser
saw but did not turn into a node, so the graph has a hole there. Known cases: Python PEP 695
generics (`def f[T](x)`, `class A[T]:`); TypeScript `export default class`,
anonymous `export default function` and generators (`function* name`). `total: 0` means every
declaration the parser looked at became a node. Nested declarations inside functions and methods
are not nodes by design and are not reported. Go, Dart and PHP do not report diagnostics yet.

## Other Commands

- `help`: list available commands.

Native `watch` recursively monitors configured source roots, adds newly created directories, and
periodically checks content fingerprints so missed filesystem events do not become silent gaps.
A batch of events that only touches ignored paths does not trigger that check; the next quiet
interval still runs it. The engine's own source signature (part of the cache key) is hashed once
per process, so heartbeats only fingerprint the project files.

The router also registers commands meant for interactive or experimental use — `interactive` (guided menu), `compare`, `simulate`, and `appmap-diff`. They are not part of this stable reference yet and may change.

## Watch events

`watch` analyzes once at boot (a failure there is fatal and the process exits 1) and then prints
one JSON object per line. After boot nothing ends the process: a failure becomes an event and
the watch keeps observing.

| `event` | Meaning |
|---|---|
| `watcher` | Watcher selected: `mode` (as requested) and `selected` (`native` or `polling`). When the native watcher could not be used it carries `reason` (`inotify_add_watch_failed`, `inotify_init_failed` or `watcher_init_failed`) and, when known, `directory` and `detail`; `selected` is then `polling`. Printed again if the native watcher degrades during the session. |
| `change` | A change was analyzed: `timestamp`, `analysis`, `hash`, `report` and `warnings` (only when present). |
| `retry` | The sources changed while the analysis was running, so the graph would have been stale. `{"reason": "sources_changed", "attempt": k}`; the reanalysis starts immediately, with no wait. At most 3 attempts in total per change. |
| `error` | Either `{"reason": "sources_changed", "attempts": 3, "message"}` (every attempt saw the sources change; the next change triggers a new analysis) or `{"message", "class"}` for any other failure in the loop. |
| `warning` | A directory disappeared between the scan and the watch registration and was dropped: `{"reason": "directory_removed_before_watch", "directory"}`. The native watcher keeps running. |

The native watcher degrades to polling, with a visible `watcher` event and an immediate
reanalysis (events may have been lost), when a directory that still exists cannot be watched
(inotify watch limit, `ENOSPC`, permissions) or the inotify instance cannot be recreated.
