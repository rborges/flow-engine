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

1. **Land pending work.** Python call resolution (cross-module, `self`, constructed instances,
   callbacks), portable appmap output, parser regression fixtures, `didYouMean` in `flow_find`, and
   callable edges. These are written and waiting to be integrated.
2. **Say what is not known.** Keep unresolved calls in the graph as edges with an explicit confidence
   (`resolved`, `inferred`, `unresolved`) instead of dropping them; report fan-in as a lower bound plus
   the unresolved calls that may reach a node; never mark a node `safeToRemove` while such calls exist.
   Snapshots record the node-id format version, so an old baseline fails loudly instead of reporting
   every node as removed. Add a caller-recall benchmark: fixtures with known callers per language and
   framework, measured in CI.
3. **Honest reports.** Analysis warnings in every CLI output, not only MCP; `architecture` reports
   "not evaluated" when no node maps to a layer; the orphan report says so when no entrypoint was found;
   each file reports declarations the parser could not turn into nodes; Python complexity counts
   branches; `python_missing_return_type` leaves the default bug total; `bugs` prints JSON like the other
   commands; `watch` survives sources changing mid-analysis and inotify failures.
4. **PHP callers.** Types of method parameters (Laravel `handle`, `__invoke`, controller actions and any
   other method), declared property types, no more same-class fallback edge for untyped properties,
   event to listener edges, CodeIgniter `load->library`/`load->model`, and `init` built from the
   Composer `psr-4`/`classmap` roots.
5. **Python and TypeScript callers.** Python signatures across lines, with spaces in the return
   annotation or with parentheses in defaults (and a
   decision on replacing the line-based Python reader with a real parser), entrypoints for script
   repositories, calls from top-level module code; TypeScript `export default class`; node-id decoding
   in search.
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

- **Python methods with a multi-line signature are dropped.** Every method whose `def` spans more than one
  line is missing from its class: four service methods and two `__init__` with keyword defaults over
  several lines. The single-line methods of the
  same classes are present. Parse the parameter list up to the closing parenthesis, not up to the end of the line.
- **Python methods whose return annotation contains a space are dropped.**
  `def upload(self, files: List[UploadFile]) -> List[Dict[str, int]]:` is missing, while
  `def check(self, valid: Set[str]) -> List[str]:` in another class is present. The `def` pattern reads
  the annotation as one run of non-space characters, so `Dict[str, int]` breaks it, and a default with
  parentheses (`x=foo()`) ends the parameter list early. Read the signature up to the final `:` with
  balanced brackets.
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
  receiver a type. Every `fanIn: 0` above has this path in common. Keep the call as an `unresolved` edge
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
