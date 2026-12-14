# Roadmap

## Current Focus

Flow Engine is an open-source, local-first dependency graph and architecture analysis engine.
The public package focuses on deterministic code facts that developers and AI assistants can inspect
without sending source code to a remote service.

## Public Core

- Multi-language parsing and dependency graph construction
- Metrics, coupling, cycles, architecture checks, orphan detection, impact, and risk
- Local CLI workflows
- Local read-only API
- MCP server
- Docker usage
- Snapshot, compare, drift, cleanup, and architecture-gate commands backed by local files
- Context and report exports for AI assistants

## Near-Term Work

- Improve parser coverage and cross-language edge detection
- Expand framework-aware entrypoint and orphan suppression rules
- Tighten architecture policy configuration
- Improve compact context exports for AI workflows
- Add more examples for CI and local development
- Keep docs aligned with the public API and CLI

## Found In Real Use (2026-10-15)

Issues hit while running `appmap --catalog` over 23 services (PHP, Python, TypeScript) and consuming
the output from another tool.

- **appmap ignores non-PHP code.** `IntegrationDetector` only scans `.php` and `.dart` files, so
  Python and TypeScript services get nodes but zero integration edges, even with literal URLs in
  `requests`/`httpx` or `fetch`/`axios` calls. Extend URL detection to the other parsed languages.
- **appmap counts every URL literal as an HTTP call.** URLs in comments, docblocks, license headers
  and static asset links (images, CDNs) become `http` edges; one legacy PHP service produced thousands
  of edges to license and documentation hosts. Skip comments and tag asset URLs.
- **`init` always writes a PHP config.** Outside Flutter, it emits `type: composer`,
  `extensions: ["php"]` and `include: ["app"]` when that folder exists, so a Python or TypeScript
  repository is analyzed with zero nodes. Detect the language from `requirements.txt`/`pyproject.toml`
  and `package.json`/`tsconfig.json`, reusing the detection the inferred read-only mode already has.
- **Static analysis loads the project's autoload.** `AstFlowRepository::analyze()` boots the project
  context first, so the Composer context `require`s `vendor/autoload.php` (and `autoload: null` falls
  back to that same file). Static analysis never needs it — only `inputs`/`run-guided` do. When the
  project's Composer platform check needs a newer PHP than the engine runtime, the process exits and
  the whole multi-service appmap is lost. Boot lazily (execution only) and isolate failures per
  service in the three catalog loops (CLI, HTTP API, MCP).
- **Empty services are silent.** A service analyzed with `nodeCount: 0` should produce a warning in
  the appmap output.
- **`fromNode` is `::unknown` for procedural code.** File nodes are created with `line: null`, so
  `NodeLocator` skips them; it also ignores `endLine`, attributing code after a method to that method.
- **Document the appmap output contract.** The CLI writes `{status, appmap}`; edges carry `fromNode`
  (not `fromNodeId`), `fromFile`, `fromLine` and `metadata.path` (no `metadata.url`). No output schema
  exists yet.

## Found In mapp Integration (2026-10-20)

Gaps seen while consuming the appmap from a cross-system catalog tool. Not prioritized yet.

- **Endpoints beyond the decorator-based frameworks.** Flask/FastAPI and Nest decorators, Go routers
  and PHP route attributes already set `http_path`; Laravel route files reach `services[].endpoints`
  since `faa9dfa`. Still missing: Django `urls.py`, Express-style `app.get('/x', handler)` registrations
  and Java/Spring (no Java analyzer), so calls into those services cannot be matched to a handler node.
- **Orphan suppression from external callers.** A route called only by another system is reported as
  an orphan. Accept a list of externally called routes or nodes (e.g. from the appmap or a catalog)
  and suppress those candidates, with the caller as evidence.
- **Not planned: SQL and env-variable edges.** SQL table/procedure access, ORM, environment variables
  read in code and service names are detected by mapp (mapp ADR-0004, 2026-10-27, option C, confirmed
  2026-11-18); porting them here would recreate two diverging rules. This engine owns HTTP between
  services (`fromNode`, `toNode`, routes) and URLs written in configuration files
  (`metadata.source = "config"`); mapp anchors its own evidence on node ids through `--nos`.
- **Schedule in script topology.** Crontab entries are recognized; expose schedule and command per
  entry so a consumer can attach "when it runs" to a job.
- **Stable evidence anchors.** Document node ids as the stable anchor for edge evidence (file and
  line change on every edit) and keep them stable across releases.

## Found In Real Use (2026-11-12)

Seen while analyzing a small Python repository (about 1,900 lines, no framework): seven top-level scripts
that loop forever and call methods of a few classes. 125 nodes, 208 edges.

- **Python complexity is always 1.** `complexity` reported 125 of 125 methods as `LOW` with
  `maxComplexity: 1`, including a 70-line method with nested `try`/`if` and fan-out 17. Branches are not
  counted for Python; `complexityScore` in `metrics` ends up being fan-out times three.
- **No entrypoints for script repositories.** `entrypoints` returned zero actionable out of 107 raw.
  A module with top-level statements (`while True:`, `if __name__ == "__main__":`) that is the command
  of a Dockerfile or compose service is an entrypoint.
- **Orphans: 77.6% false positives.** Calls on a freshly constructed instance (`Repo().method()`),
  methods passed as callbacks (`run(self._handler)`), `@staticmethod`/`@classmethod` called through the
  class and calls from top-level module code are not resolved, so methods that are called show
  `fanIn: 0` and `safeToRemove: true`. With no entrypoints detected, the orphan report should say so
  instead of listing most of the code base.
- **`python_missing_return_type` drowns the bug report.** 75 of 76 findings were this type, in a
  project whose mypy run is clean. Make it opt-in or `INFO`, out of the default total.
- **`architecture` says clean when nothing was classified.** All 125 nodes were in layer `Unknown` and
  the result was `isClean: true`. Report "not evaluated" when no node maps to a layer.
- **`bugs` prints text by default, the other analysis commands print JSON.** A consumer has to know to
  pass `--format=json` for this one command.

## Found In Real Use (2026-12-06)

Seen in a Laravel 12 monorepo (DDD layers, ~22k PHPUnit tests) while sizing the blast radius of two changes
before review.

- **Method-injected dependencies are not resolved, so real callers disappear.** Laravel injects services
  into `handle()` of queued jobs, listeners and commands, and into controller actions, by the parameter
  type. `flow_impact` on `ItemPriceByCatalogBuilder::build` listed one upstream caller and missed
  `SyncItemPriceToMarketplaceJob::handle(..., ItemPriceByCatalogBuilder $priceByCatalogBuilder)` →
  `$priceByCatalogBuilder->build(...)`. `DeliverBillingNoticeUseCase::execute` reported `fanIn: 0`
  although `DeliverBillingNoticeJob::handle(DeliverBillingNoticeUseCase $useCase)` is its only caller —
  an orphan report would call it safe to remove. Resolve `$param->method()` through the declared type of
  the method parameter (same rule already used for constructor-promoted properties), at least for
  `handle`, `__invoke` and controller actions; if not resolved, mark the edge as unknown instead of
  reporting `fanIn: 0`.
- **Event → listener wiring is invisible, so ordering coupling between listeners is too.** Listeners
  registered with `Event::listen(Event::class, Listener::class)` in a service provider have no upstream:
  `CreateNagOnAttendanceNeedsHuman::handle` reported `fanIn: 0`. In the same change two listeners of one
  event (`AttendanceNeedsHuman`) became order-dependent — the second reads the session the first creates —
  and nothing in the graph showed they share a trigger. Model `Event::listen`/`$listen` registrations as
  edges from the dispatch sites of the event (`dispatch(new X)`, `event(new X)`, `EventDispatcherInterface::dispatch`)
  to each listener, keeping registration order, so `flow_impact` on a listener lists its siblings.

## Found In Real Use (2026-12-14)

Seen on the same Laravel 12 monorepo (~8.7k versioned PHP/TS/JS files), with the MCP server started per
session through `docker run --rm -i composer:2 php bin/engine.php mcp`, on a 30-core VM.

- **Running the MCP server in a throwaway container loses the cache on every session.** The container
  runs as root with `HOME=/root`, so `StateDirectory` writes to `/root/.cache/flow-engine` inside the
  container and `--rm` throws it away. Every new session pays the cold analysis: a `flow_find` for one
  class took 322 s and 330 s in two fresh processes. Running the same container with
  `--user "$(id -u):$(id -g)" -e HOME="$HOME" -v "$HOME/.cache/flow-engine:$HOME/.cache/flow-engine"`
  made the first call 334 s and the same call in a new process 7.9 s (13 MB of state). Document the
  state mount in `docs/docker.md` and `docs/mcp.md`, including the lighter option already supported by
  `StateDirectory` (`-e FLOW_ENGINE_STATE_DIR=<dir> -v <dir>:<dir>`, writable by the container user),
  and have `doctor` (or a startup line on stderr) warn when the state directory sits on an ephemeral
  root `HOME`. Fixed (partial): documented the state mount in `docs/docker.md` and `docs/mcp.md` (both options); the `doctor`/startup warning for an ephemeral root `HOME` is still open.
- **A cold first call blocks for minutes with no progress signal.** The cold calls above took 322-334 s
  with no output at all, which looks the same as a hang from the client side. Emit MCP progress notifications (or at least stderr lines with
  files parsed / total) during the initial analysis. Fixed: a cold analysis writes `flow-engine: analysis: parsing files N/TOTAL` to stderr (at most every 2 s) and sends `notifications/progress` when the client passes `_meta.progressToken`; STDOUT stays JSON-RPC only.
- **`flow_lookup` on one method never answered.** With `targetType: node` it ran for more than
  24 minutes at 100% CPU (~650-760 MB RSS), with a warm cache and default depth, for
  `Application\Billing\UseCases\StartTrialUseCase::execute` (`fan_in: 1` according to `flow_find`).
  Seen twice; both runs were killed. A one-hop lookup on a method with one caller should be bounded by
  its neighborhood; add a time/node budget that returns a partial result with a warning instead of
  spinning. Fixed: root cause was `Flow::node()` doing a linear scan, called twice per edge by `relatedAreasForNodes` (edges x nodes, hours on the monorepo); it now uses a lazy id index. No time/node budget was added: the lookup is bounded by the graph size again.
- **`flow_find` returns a class id that `flow_lookup targetType: node` rejects** (`Unknown node target:
  Application\Billing\UseCases\StartTrialUseCase`). Either accept the class id (and list its methods) or
  make the error say that `node` expects `Class::method` and suggest the matches. Fixed: the error now says `node` expects `Class::method` and lists the methods of that class (a class id is not accepted, so `node` keeps meaning exactly one method).
- **Stopping the client does not stop the work.** When the MCP client goes away mid-call, `php` keeps
  computing as PID 1 of the container (it did not stop on SIGTERM; 39 min at 100% CPU until
  `docker kill`). Handle
  stdin EOF and SIGTERM by aborting the current analysis and exiting. Fixed: SIGTERM/SIGINT handlers (when `ext-pcntl` exists) exit even mid-analysis, and the cold-analysis progress hook exits when the parent process is gone. Not covered: STDIN EOF during a call (the loop only reads STDIN between requests) and containers without `ext-pcntl` (stop with `docker kill`).

## Longer-Term Public Work

- More deterministic reports
- Better large-repository performance
- More language fixtures and regression tests
- Additional local export formats
- Stronger MCP discovery and lookup workflows

## Not In The Public Core

Some advanced product workflows may live outside this repository later. The public core should stay
useful on its own: local, scriptable, inspectable, and safe to run in private codebases.
