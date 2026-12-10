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

## Found In Real Use (2026-11-23)

Seen while asking `flow_impact`/`flow_risk` about a bug fix in a Python robot repository (classes
called as `Repo().method()`, imports relative to a subfolder that is on `sys.path`).

- **Fixed: called Python code reported with no caller.** `flow_impact` showed `fanIn: 0` for a method
  called as `Library().document(...)`, for helpers called through `self.`, and for every function
  imported from another module; a function whose signature held a call (`def f(p=Params())`) or
  spanned lines was not a node at all, so `flow_find` could not find it. `PythonParser` now resolves
  imports to the project file (searching from the importing file up to the root, relative imports
  included), `self`/`cls`/`super()` calls, constructed instances, classes, typed locals, parameters
  and attributes, inherited methods, and bound methods passed as callbacks. Orphans in that repository
  went from 100 (73.5%) to 26 (18.7%). This covers most of the 2026-11-12 orphan item; still open
  from it: calls from top-level module code and entrypoints for script repositories.
- **Fixed: `flow_risk` showed `level: LOW` next to `metrics.riskLevel: HIGH`.** They are two scales
  (weighted change-risk score, fan-in/fan-out thresholds). The payload now names the second one
  `couplingLevel` and adds `levelNote` when they disagree. Still open: decide whether one scale should
  feed the other, and whether `metrics.riskLevel` keeps that name in the next major version.
- **Still unresolved in Python.** Receivers whose type is not written in the file (untyped parameters,
  values returned by a call, `getattr`), decorators that replace the function, plain functions
  passed as callbacks and `import a.b` used as `a.b.f()`. Text inside docstrings is still scanned
  for calls. An import is matched to the nearest project file with that name, so a project module
  named like a library (`utils/logging.py`) shadows it for its neighbours. A node with no caller in a Python project still needs a text search before
  anyone calls it dead code.
- **Test suite on Windows.** 13 tests fail when the suite runs on Windows (`StalenessChecker`,
  `FlowCache`, `DockerTopologyAnalyzer`, `WatchDirectoryCollector`, `InfraMapBuilder`, `McpServer`,
  `Container`, `AstFlowRepository` scan membership). The ones inspected compare paths built with
  mixed separators; the cause of the others was not checked.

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

## Longer-Term Public Work

- More deterministic reports
- Better large-repository performance
- More language fixtures and regression tests
- Additional local export formats
- Stronger MCP discovery and lookup workflows

## Not In The Public Core

Some advanced product workflows may live outside this repository later. The public core should stay
useful on its own: local, scriptable, inspectable, and safe to run in private codebases.
