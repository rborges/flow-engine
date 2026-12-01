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

- **Fixed: Python complexity is always 1.** `complexity` reported 125 of 125 methods as `LOW` with
  `maxComplexity: 1`, including a 70-line method with nested `try`/`if` and fan-out 17. `PythonParser`
  now counts decision points per function, method and module (`if`/`elif`, ternary and comprehension
  `if`, `for`/`while`, `except`, `case`, `and`/`or`) outside strings and comments, and `complexity`,
  `impact-report` and `change-risk` read it. `complexityScore` in `metrics` is a coupling score by
  design (fan-in, fan-out, blast radius) and did not change.
- **Fixed: no entrypoints for script repositories.** `entrypoints` returned zero actionable out of 107
  raw. Module-level code is now a file node (`python:file:<path>`, replacing the `::__main__` node)
  marked as a `cli` entrypoint when it has an `if __name__ == "__main__":` block, a top-level `while`
  loop or a top-level call to a function of the same file (`main()`, `asyncio.run(main())`);
  `entrypoints` adds `startedBy` when a Dockerfile `CMD`/`ENTRYPOINT` or a compose
  `command`/`entrypoint` runs the file, and that alone also makes it actionable in `entrypoints`,
  `flow_map` and `flow_lookup` (single project; catalogs do not read container commands yet).
- **Orphans: 77.6% false positives.** The unresolved calls are fixed (2026-11-23 and the top-level
  module code above). Still open: with no entrypoints detected, the orphan report should say so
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
  went from 100 (73.5%) to 26 (18.7%). This covers most of the 2026-11-12 orphan item.
- **Fixed: `flow_risk` showed `level: LOW` next to `metrics.riskLevel: HIGH`.** They are two scales
  (weighted change-risk score, fan-in/fan-out thresholds). The payload now names the second one
  `couplingLevel` and adds `levelNote` when they disagree. Still open: decide whether one scale should
  feed the other, and whether `metrics.riskLevel` keeps that name in the next major version.
- **Fixed: plain callbacks, dotted imports, docstrings, stdlib shadowing.** Functions passed by name
  (`Thread(target=work)`, `{"a": handler}`) are `py_ref` edges, `import a.b` resolves `a.b.f()` and
  `a.b.Repo.build()`, strings and docstrings are no longer scanned for calls (f-string expressions
  are), and a line of a multi-line string no longer ends the function it sits in. A standard library
  name (`import logging`) resolves to a project file only at the root or beside a script, the
  directories Python searches before the standard library.
- **Still unresolved in Python.** Receivers whose type is not written in the file (untyped parameters,
  values returned by a call, `getattr`) and decorators that replace the function. A project module
  named like a third-party package (`utils/requests.py`) still shadows it for its neighbours, since
  the installed packages are not known, and a stdlib-named project module in a subfolder that is
  on `sys.path` (`app/queue.py` imported from `app/tasks.py`) is not found unless the importer is a
  script. A script whose module code only calls libraries (`app.run()`) gets no file node, so a
  container command cannot surface it. A relative container path is tried from the Dockerfile's
  directory or the compose `build.context`, then from the project root, then as a suffix naming
  one file; `WORKDIR` is not read. A node with no caller in a Python project still needs a text
  search before anyone calls it dead code.
- **Test suite on Windows.** 13 tests fail when the suite runs on Windows (`StalenessChecker`,
  `FlowCache`, `DockerTopologyAnalyzer`, `WatchDirectoryCollector`, `InfraMapBuilder`, `McpServer`,
  `Container`, `AstFlowRepository` scan membership). The ones inspected compare paths built with
  mixed separators; the cause of the others was not checked.

## Longer-Term Public Work

- More deterministic reports
- Better large-repository performance
- More language fixtures and regression tests
- Additional local export formats
- Stronger MCP discovery and lookup workflows

## Not In The Public Core

Some advanced product workflows may live outside this repository later. The public core should stay
useful on its own: local, scriptable, inspectable, and safe to run in private codebases.
