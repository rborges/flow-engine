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
the output from another tool. All fixed:

- **Fixed: appmap ignored non-PHP code.** Python, TypeScript/JavaScript and Go services now get HTTP
  edges (`353e8ed`).
- **Fixed: appmap counted every URL literal as an HTTP call.** URLs in comments are skipped and static
  assets are tagged with `metadata.kind`, out of the service edges (`9a38d77`).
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

- **Endpoints beyond the decorator-based frameworks.** Django `urls.py` and Express registrations
  (routers and sub-apps mounted with `use`) reach `services[].endpoints` since PR #4. Still missing:
  Java/Spring (no Java analyzer), DRF `DefaultRouter`, Express apps received as a function parameter,
  wrapped handlers (`asyncHandler(fn)`), Koa and Fastify.
- **Fixed: orphan suppression from external callers.** `entrypoints.externalCallers` in
  `flow-engine.json` and `orphans --appmap=` list the suppressed candidates in `suppressedOrphans` with
  the caller as evidence (PR #5).
- **Not planned: SQL and env-variable edges.** SQL table/procedure access, ORM, environment variables
  read in code and service names are detected by mapp (mapp ADR-0004, 2026-10-27, option C, confirmed
  2026-11-18); porting them here would recreate two diverging rules. This engine owns HTTP between
  services (`fromNode`, `toNode`, routes) and URLs written in configuration files
  (`metadata.source = "config"`); mapp anchors its own evidence on node ids through `--nos`.
- **Fixed: schedule in script topology.** Each crontab entry carries its schedule, command and resolved
  script in `flow_infra_map` (PR #6). Still open: files named `*.cron` or under `cron.d/`, and Laravel
  `$schedule` in `app/Console/Kernel.php`.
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
- **Fixed: orphans, 77.6% false positives.** The unresolved calls are fixed (2026-11-23 and the
  top-level module code above), and with no entrypoints detected the orphan report now warns that its
  result is unreliable (PR #5).
- **Fixed: `python_missing_return_type` drowned the bug report.** It and PHP `missing_return_type` are
  `INFO`, listed only with `--type=` (PR #2).
- **Fixed: `architecture` said clean when nothing was classified.** It reports
  `status: not_evaluated` with a reason, and `architecture-gate` warns (PR #2).
- **Fixed: `bugs` printed text by default.** It prints JSON like the other analysis commands;
  `--format=text` keeps the old report (PR #2, breaking).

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
- **Fixed: test suite on Windows.** The tests built expected paths with mixed separators or the 8.3
  short temp name; the POSIX permission checks run only on POSIX (PR #1).

## Found In Real Use (2026-11-30)

Seen while running `impact`/`trace`/`change-risk` on a CodeIgniter 3 repository (`application/` plus a
PSR-4 `src/`) to plan a bug fix in a library used by CLI controllers.

- **Fixed: CodeIgniter-loaded libraries had no caller.** `$this->load->library()`/`model()` (alias,
  subfolder, array form) and a property copied into another property resolve to the project class
  (PR #3). Still open: libraries loaded in `config/autoload.php` or in a parent controller
  (`MY_Controller`), `get_instance()`, `MY_`-prefixed core extensions and chained calls.
- **Fixed: `init` picked one PHP root and ignored the Composer map.** `scan.include` comes from the
  `psr-4`/`classmap` roots plus `app/` and `application/`, and `flow_map` warns when a `psr-4` root is
  not scanned (PR #3).

## Found During Review (2026-12-01)

Seen while reviewing the changes above. Not prioritized yet.

- **`solid` and `patterns` still print text by default**, unlike the other analysis commands.
- **Routes reported as orphans.** `OrphanCodeDetector` does not exempt nodes with `http_method`/
  `http_path`, which `flow_map` counts as HTTP entrypoints, unless the class name says Controller.
- **Trailing slash read as a parameter.** A call to `/api/users/` can resolve `toNode` to a
  `/api/users/{id}/` route; trailing slashes are the norm in Django.
- **`architecture-gate` has no strict mode** to fail when the architecture is not evaluated.
- **The state directory is not private on Windows.** `chmod` only toggles the read-only flag there;
  restricting it needs ACLs.
- **Python classes and one-line functions.** A class whose bases span lines is not registered, and
  `def f(): return helper()` on one line loses its edges.

## Longer-Term Public Work

- More deterministic reports
- Better large-repository performance
- More language fixtures and regression tests
- Additional local export formats
- Stronger MCP discovery and lookup workflows

## Not In The Public Core

Some advanced product workflows may live outside this repository later. The public core should stay
useful on its own: local, scriptable, inspectable, and safe to run in private codebases.
