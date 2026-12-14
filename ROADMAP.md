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

## Plan (2026-12)

Most real-use reports below repeat one failure: code that is called shows `fanIn: 0`, so `impact`
misses callers and `orphans` calls live code safe to remove. The cause is in the analyzers: a call whose
receiver type is not resolved is dropped without a trace (`MethodCallVisitor`, "cannot infer, ignore").
Fixing receivers one framework at a time never ends, so the plan first makes the graph say what it does
not know, then measures how many callers it finds, then raises that number.

Milestones run in order; each one closes with the test suite, the architecture gate and docs updated.
Open work is tracked as [GitHub issues](https://github.com/rborges/flow-engine/issues), with GitHub milestones
for milestones 6 and 7.

1. **Land pending work.** Python call resolution (cross-module, `self`, constructed instances,
   callbacks), portable appmap output, parser regression fixtures, `didYouMean` in `flow_find`, and
   callable edges. Done in engine `4.45.0`, which also fixes the architecture gate that failed CI.
2. **Say what is not known.** Keep unresolved calls in the graph as a list of their own (caller, method
   name, file and line) instead of dropping them, and give every edge a confidence (`resolved` or
   `inferred`); report fan-in as a lower bound plus
   the unresolved calls that may reach a node; never mark a node `safeToRemove` while such calls exist.
   Snapshots record the node-id format version, so an old baseline fails loudly instead of reporting
   every node as removed. Add a caller-recall benchmark: fixtures with known callers per language and
   framework, measured in CI. Done in engine `4.46.0`; first benchmark: PHP plain 0.67, Python plain 0.83,
   Laravel 0.00, CodeIgniter 0.00, TypeScript plain 0.00 (see 2026-12-10).
3. **Honest reports.** Analysis warnings in every CLI output, not only MCP; `architecture` reports
   "not evaluated" when no node maps to a layer; the orphan report says so when no entrypoint was found;
   each file reports declarations the parser could not turn into nodes; Python complexity counts
   branches; `python_missing_return_type` leaves the default bug total; `bugs` prints JSON like the other
   commands; `watch` survives sources changing mid-analysis and inotify failures. Done in engine
   `4.47.0`.
4. **PHP callers.** Types of method parameters (Laravel `handle`, `__invoke`, controller actions and any
   other method), declared property types, no more same-class fallback edge for untyped properties,
   event to listener edges, CodeIgniter `load->library`/`load->model`, and `init` built from the
   Composer `psr-4`/`classmap` roots. Done in engine `4.48.0`: recall 1.00 on the PHP plain, Laravel and CodeIgniter
   fixtures, and 32% fewer unresolved calls on this repository.
5. **Python and TypeScript callers.** A decision on replacing the line-based Python reader with a
   real parser, re-exported classes and loop variables in Python, a per-file cache that follows
   imported files, entrypoints for script
   repositories, calls from top-level module code; TypeScript `export default class`; node-id decoding
   in search. Done in engine `4.49.0`: recall 1.00 on the Python and TypeScript fixtures; the
   Python reader stays line-based (a real parser is tracked in #39).
6. **Agent ergonomics.** Approximate targets in `flow_impact`/`flow_lookup`, separator- and
   case-insensitive search, a response budget that holds end to end, search for domain literals.
7. **Wider coverage.** Polymorphic callers through interfaces as `inferred` edges, test callers behind
   an opt-in, Django `urls.py` and Express-style route registrations, orphan suppression from external
   callers, crontab schedule in the script topology.

Not planned: ingesting documents, PDFs or media, or anything that needs a language model to build the
graph. The graph stays deterministic.

## Found In Real Use (2026-10-15)

Issues hit while running `appmap --catalog` over 23 services (PHP, Python, TypeScript) and consuming
the output from another tool. All fixed:

- **Fixed: appmap ignored non-PHP code.** Python, TypeScript/JavaScript and Go services now get HTTP
  edges (`353e8ed`).
- **Fixed: appmap counted every URL literal as an HTTP call.** URLs in comments are skipped and static
  assets are tagged with `metadata.kind`, and excluded from service edges (`9a38d77`).
- **Fixed: `init` always wrote a PHP config.** Python, TypeScript and mixed repositories are detected
  through `ProjectProfileDetector`, shared with the inferred read-only mode (`d033336`).
- **Fixed: static analysis loaded the project's autoload.** The boot runs only for
  `inputs`/`run-guided`, and a failing service is reported as `failed` while the others go on
  (`20be1d2`).
- **Fixed: empty services were silent.** The appmap warns on an empty or failed service (`458ec8d`).
- **Fixed: `fromNode` was `::unknown` for procedural code.** It is resolved by the node's line range
  and by the file node (`7788285`).
- **Fixed: no appmap output contract.** `docs/appmap.md` and `appmap-output.schema.v*.json`, checked
  by a contract test (`0b01ac6`).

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
  named like a library (`utils/logging.py`) shadows it for its neighbours. A class re-exported by a
  package `__init__` and called as `pkg.Repo().build()` gives no edge, and a loop variable that reuses
  a parameter name (`for repo in items:`) keeps the parameter's type. The per-file cache is keyed on
  the scanned `.py` files, so a change in an imported file outside `scan.include` does not refresh the
  edges that point to it. A node with no caller in a Python project still needs a text search before
  anyone calls it dead code.
- **Test suite on Windows.** 13 tests fail when the suite runs on Windows (`StalenessChecker`,
  `FlowCache`, `DockerTopologyAnalyzer`, `WatchDirectoryCollector`, `InfraMapBuilder`, `McpServer`,
  `Container`, `AstFlowRepository` scan membership). The ones inspected compare paths built with
  mixed separators; the cause of the others was not checked.

## Found In Real Use (2026-11-30)

Seen while running `impact`/`trace`/`change-risk` on a CodeIgniter 3 repository (`application/` plus a
PSR-4 `src/`) to plan a bug fix in a library used by CLI controllers.

- **CodeIgniter-loaded libraries have no caller.** `$this->load->library('mailer')` exposes the object
  as `$this->mailer`; calls through it are not resolved. `trace --direction=upstream` on the library's
  send method returned only a sibling method of the same class, missing two CLI controllers: one
  calling `$this->mailer->send()` directly, another copying `$this->mailer` into `$this->channel` and
  calling it from there. Map `load->library`/`load->model` names (lowercased file name → class) to
  typed properties, and follow a property copied into another property.
- **`init` picks one PHP root and ignores the Composer map.** `InitCommand::buildPhpConfig()` includes
  `app`, else `src`, else `.`. It does not read `autoload.psr-4` from `composer.json`, nor recognize the
  CodeIgniter `application/` folder. A repository with both `application/` and `src/` (mapped in
  `psr-4`) gets `src` only. A hand-written config with the opposite gap (`application` without `src`)
  leaves the domain classes without nodes, so `impact` cannot cross from the controllers into them.
  Build `include` from the `psr-4`/`classmap` roots plus the framework folders that are detected, and
  warn in `flow_map` when a `psr-4` root is outside `include`.

## Found In Real Use (2026-12-02)

Seen while analyzing a FastAPI service (about 60 Python files, no `flow-engine.json`, `inferred_read_only`)
to find the callers of a method before a bug fix. Two parser gaps made `flow_find`, `flow_impact` and
`flow_risk` answer "Node not found" for the methods that mattered; the callers were found only by text search.

- **Fixed: Python methods with a multi-line signature were dropped**, and so were methods whose return
  annotation contains a space (`-> List[Dict[str, int]]`) or whose defaults contain parentheses. The
  `def` reader now follows the signature across lines (2026-11-23 fix, released with milestone 1).
- **A dropped method is indistinguishable from an absent one.** `flow_find` lists the class with the
  remaining methods and no warning. Report, per file, `def` lines the parser could not turn into nodes.

## Found In Real Use (2026-12-06)

Seen in a Laravel 12 monorepo (DDD layers, ~22k PHPUnit tests) while sizing the blast radius of two changes
before review.

- **Method-injected dependencies are not resolved, so real callers disappear.** Laravel injects services
  into `handle()` of queued jobs, listeners and commands, and into controller actions, by the parameter
  type. `flow_impact` on a builder's `build` method listed one upstream caller and missed a queued job whose
  `handle(..., PriceBuilder $builder)` calls `$builder->build(...)`. A use case's `execute` reported
  `fanIn: 0` although a job's `handle(NoticeUseCase $useCase)` is its only caller —
  an orphan report would call it safe to remove. Resolve `$param->method()` through the declared type of
  the method parameter (same rule already used for constructor-promoted properties), at least for
  `handle`, `__invoke` and controller actions; if not resolved, mark the edge as unknown instead of
  reporting `fanIn: 0`.
- **Event → listener wiring is invisible, so ordering coupling between listeners is too.** Listeners
  registered with `Event::listen(Event::class, Listener::class)` in a service provider have no upstream:
  a listener's `handle` reported `fanIn: 0`. In the same change two listeners of one
  event became order-dependent — the second reads the session the first creates —
  and nothing in the graph showed they share a trigger. Model `Event::listen`/`$listen` registrations as
  edges from the dispatch sites of the event (`dispatch(new X)`, `event(new X)`, `EventDispatcherInterface::dispatch`)
  to each listener, keeping registration order, so `flow_impact` on a listener lists its siblings.

## Found In Code Review (2026-12-09)

Read while comparing the engine with other code-graph tools and checked on a two-class fixture.

- **Unresolved calls are dropped without a trace.** `MethodCallVisitor` returns without an edge when it
  cannot infer the receiver's class. `class Job { function handle(Mailer $m) { $m->send(); } }` leaves
  `Mailer::send` with no caller: only constructor parameters, `new`, `$this`, static properties and assigned locals give a
  receiver a type. Every `fanIn: 0` above has this path in common. Keep the call as an unresolved call
  (method name and file:line) and let `impact`/`orphans` count it.
- **An untyped property invents a same-class edge.** For `$this->mailer->send()` with no known type for
  `mailer`, inside `function notify()`, the visitor falls back to the current class and records
  `Job::notify → Job::send`, a call
  that does not exist. It hides the real callee and inflates the sibling's fan-in. Drop the fallback; the
  call becomes `unresolved`.
- **Declared property types are not read.** `private Mailer $mailer;` does not type `$this->mailer`;
  only constructor parameters and `$this->x = new X()` do.
- **The Python reader is line-based.** Classes and `def` are matched by regular expressions on one
  line, so a signature that spans lines, has spaces in its return annotation or parentheses in a
  default drops the node (see 2026-12-02). Reading up to the final `:` fixes the reported cases; a real parser would close the class of bugs.

## Found By The Recall Benchmark (2026-12-10)

- **Fixed in `4.49.0`: TypeScript missed calls through `this` and misattributed imported calls.** In a two-file fixture,
  `this.normalize()` inside `getUser` gives no edge, `normalize → formatName` gives none either, and
  the imported `formatName` call is attributed to `getUser`, the first function of the file, which
  never calls it. The same call also produces an edge to a `ts_import:` id that is not a node.
- **Fixed in `4.49.0`: `flow-engine.json` rejected `context.type: go`.** The Go analyzer exists, but a Go project cannot
  be configured explicitly ("Unsupported project context: go").
- **`orphans` is slow on a mid-size repository.** About 78 seconds on this repository with a warm
  cache, the same before and after the call-resolution changes. Not profiled yet.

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

## Found During Review (2026-12-01)

Seen while reviewing the Bitbucket line before the two lines were unified. Not prioritized yet.

- **`solid` and `patterns` still print text by default**, unlike the other analysis commands.
- **Routes reported as orphans.** `OrphanCodeDetector` does not exempt nodes with `http_method`/
  `http_path`, which `flow_map` counts as HTTP entrypoints, unless the class name says Controller.
  Partly fixed on 2026-12-14: such a project is no longer reported as `no_entrypoints`, but the routes
  can still be listed as candidates.
- **Trailing slash read as a parameter.** A call to `/api/users/` can resolve `toNode` to a
  `/api/users/{id}/` route; trailing slashes are the norm in Django.
- **The state directory is not private on Windows.** `chmod` only toggles the read-only flag there;
  restricting it needs ACLs.
- **Endpoints beyond the decorator-based frameworks.** Django `urls.py` and Express registrations reach
  `services[].endpoints`. Still missing: Java/Spring, DRF `DefaultRouter`, Express apps received as a
  function parameter, wrapped handlers (`asyncHandler(fn)`), Koa and Fastify.
- **Crontab files only by name.** Files named `*.cron` or under `cron.d/` and Laravel `$schedule` in
  `app/Console/Kernel.php` are not read.

## Left Open By The Unification (2026-12-14)

Where the two lines decided differently and this line's behavior was kept; each needs a decision before
it changes.

- **Python script evidence.** The other line marked a module with a top-level `while` loop or a
  top-level call to its own function as a `cli` entrypoint without a container command; here
  `worker.py` with only `while True:` is not an entrypoint, and a top-level call marks the called
  function as `script` instead. The other line also had a file node (`python:file:<path>`) that carried
  module-level edges of libraries (`HANDLERS[x] = cleanup`); here only scripts get a `::__main__` node,
  so a function referenced only from library module code can still look orphaned.
- **Risk does not say when complexity was not computed.** `flow_impact`/`flow_risk` score a node of a
  language without a branch counter (Go, Dart) with complexity `0`, while `complexity` reports `null`.
- **Case-insensitive excluded paths on Windows.** The "outside scan.include" warning compares roots
  without case on Windows, but `isPathIgnored` still compares with case.

## Left Open By The Issues Batch (2026-12-14)

- **`new self()`/`new static()` resolve to a fake class.** They produce edges to
  `<Namespace>\self::__construct` instead of the enclosing class's constructor.
- **PHP complexity is looked up by method name in the file.** With two classes in one file,
  `Second::run` gets the complexity of `First::run`, and a method can get that of a homonymous method of
  an anonymous class declared earlier (pinned by the #47 golden; needs its own fix).
- **TypeScript complexity edge cases.** A conditional type (`A extends B ? C : D`) counts as a ternary;
  an optional method signature (`foo?(): T`) is not handled.
- **`TypeScriptParser::parse` complexity 122** (`typeHierarchy` 28, `collectSymbols` 18) after #37;
  under 15 needs the node and edge passes split into their own classes. Two moved MCP methods also stay
  above 15: `McpToolOutput::attachCatalogMetadata` (19) and `MinimalContextMarkdown::build` (28).
- **Go parser beyond the module index.** Package variables, dot imports, multi-line signatures, generic
  receivers and calls on a call result with a known return type stay unresolved.
- **PHP polymorphism gaps.** An interface extending another interface, implementations from traits and
  inherited methods that the class does not declare are not followed; `via_interface` edges are not in
  `flow_lookup` neighbors nor in diagrams.
- **`flow_impact` `downstream` lists `via_interface` implementations** while `fanOut` excludes them;
  align or label them.
- **TypeScript inheritance gaps.** Inherited static methods, `new Sub()` reaching an inherited
  constructor, interfaces inside `namespace`, and barrel shapes `export * as ns`, `export { default }`
  and local re-exports of an import.
- **`includeTests` costs a second, uncached parse** on every call with the option on; test folders are
  fixed to `tests/` and `test/`; the plain `impact` CLI and the HTTP API do not list test callers.
- **Literal search.** Python nodes have no end line, so a module-level literal after a `def` is
  attributed to that function; a term present only in escaped form in the source is not found.
- **The `windows-tests` CI job is not part of `track-main`**; Windows-only tests still shell out to
  `rm -rf` for cleanup and leave temp folders behind without `sh`.
- **Large Infrastructure layer analysis (#47).** A real ~0.9k-file layer took 275 s to analyze; no
  synthetic shape reproduced it (all linear). Needs a per-file profile on the real repository; the CLI
  progress now shows where it stops.

## Longer-Term Public Work

- More deterministic reports
- Better large-repository performance, including a cheaper `watch` heartbeat (memoized engine
  signature, no change check when no relevant event arrived)
- Split the TypeScript lexical scanner out of the parser, after the parser regression fixtures land
- Decide whether the change-risk score and the fan-in/fan-out coupling level should stay two scales
- Make the test suite pass on Windows (path separators in cache, watch and Docker topology tests)
- More language fixtures and regression tests
- Additional local export formats
- Stronger MCP discovery and lookup workflows

## Not In The Public Core

Some advanced product workflows may live outside this repository later. The public core should stay
useful on its own: local, scriptable, inspectable, and safe to run in private codebases.
