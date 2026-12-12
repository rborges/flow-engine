# Concepts

## Node

A node is a code element Flow Engine can reason about, such as a method, function, class-like unit, route handler, or module-level function.

PHP example: `App\\Service\\OrderService::process`.

Other languages prefix IDs with the language and module path, such as
`python:app.services.orders.OrderService::process` or
`typescript:src.orders.OrderService::process`. Nested Go packages use their path relative to
the analyzed project behind an explicit path boundary, for example
`go:~path~.services.shared.automerge::TestMain`; a root-level Go
file keeps its declared package name, such as `go:main::Run`. When a directory contains a
different declared package, as with an external `_test` package, the ID adds an escaped
`@package` suffix, for example `go:~path~.pkg.auth@auth_5Ftest::New`.
TypeScript namespaces use an explicit identity boundary, for example
`typescript:src.client.~namespace~.Api.Internal.Client::fetch`. This keeps namespace segments
distinct from file and directory segments. Literal `.`, `~`, and `%` characters inside a path
segment are encoded as `%2E`, `%7E`, and `%25`; this also distinguishes `a.b/c.ts` from
`a/b.c.ts`. TypeScript IDs containing dotted filenames therefore change after this release.

## Edge

An edge is a relationship between nodes: calls, framework entrypoints, route links, HTTP calls, imports, and other detected dependencies.

Every edge carries a `confidence`:

- `resolved` (default): the target follows from the code (declared type, `new`, `$this`).
- `inferred`: the target was deduced from class hierarchy or a framework convention, without an explicit type.

### Unresolved calls

A method call whose receiver the analyzer cannot type (`$m->send()` with an untyped `$m`, `$this->mailer->send()` with an untyped property) is not an edge. It is recorded as an unresolved call with the calling node, method name, file, line and receiver text. A dynamic name (`$obj->$name()`) is recorded with a `null` method name and matches no target. Unresolved calls never enter cycles, paths, `fanOut` or the appmap. Flow Engine no longer links an untyped `$this->prop->m()` to a method of the same class.

## Flow

A flow is the graph formed by nodes and edges.

Use `flow <path>` or `nodes <path>` to inspect it from the CLI.

## Metrics

Metrics measure graph shape: fan-in, fan-out, coupling, hotspots, and counts.

`fanIn` counts only `resolved` edges: it is the proven minimum number of callers, not the exact number. `flow_impact`, `flow_risk` and the node lookup add the evidence `fanIn` leaves out:

- `inferredCallers`: nodes with an `inferred` edge to the target.
- `possibleCallers`: up to 20 unresolved calls to a method with the same name (`fromNodeId`, `file`, `line`, `receiver`), with the full count in `possibleCallersTotal`.
- `fanInIsLowerBound`: `true` when either list is not empty, meaning the real fan-in may be higher.

`flow_map` reports `project.callResolution` (`resolved`, `inferred`, `unresolved`, `unresolvedTracked`, `unresolvedRatio`, plus `byLanguage` when the project has more than one language), counting call edges and unresolved calls. A high `unresolvedRatio` means fan-in and orphan results are weak for that project. A `null` ratio (`unresolvedTracked: false`) means the language's parser does not record unresolved calls yet, so the weakness is unknown.

## Cycle

A cycle is a dependency loop. Flow Engine reports exact cycle members.

## Architecture Rule

Architecture rules define allowed and forbidden dependencies between layers or areas.

Example: domain code should not depend on infrastructure code.

## Orphan Candidate

An orphan candidate is code with no detected incoming path after framework-aware suppression rules are applied.

A candidate that has `inferredCallers` or `possibleCallers` is never `safeToRemove`: its confidence is capped below the threshold, `reason` cites the unresolved calls, and `possibleCallersTotal` gives their count.

## Context Export

Context export turns graph facts into compact Markdown for AI assistants.

Use `context <path> --minimal` for a small export, or `context <path> --entrypoint=<node>` for focused context around one code path.
