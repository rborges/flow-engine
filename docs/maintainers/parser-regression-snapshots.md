# Parser Regression Snapshots

Parser regression fixtures live in `tests/fixtures/parser-regression`.

`ParserRegressionSnapshotTest` parses fixed PHP, TypeScript, JavaScript, and
Python files and compares normalized nodes, edges, symbols, metadata, line
numbers, languages, and relative paths against JSON snapshots in
`tests/fixtures/parser-regression/expected`.

When parser behavior changes intentionally:

1. Update or add the source fixture first.
2. Run the parser snapshot test and inspect the diff.
3. Update the matching JSON snapshot only after confirming the new graph output
   is the intended contract.
4. Run the focused parser tests before broader suites.

Do not replace snapshots with empty or partial output just to make tests pass.
The snapshots are guardrails for parser refactors.

