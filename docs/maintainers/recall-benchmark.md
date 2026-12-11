# Caller recall benchmark

`tests/fixtures/recall/<fixture>/` holds a minimal project per language or framework, plus what a
person reading the code knows about its calls:

- `flow-engine.json` and the source files, analyzed through the real engine (`Container`, no cache).
- `expected-callers.json`: `{ "<target node id>": ["<caller node id>", ...] }`, written by hand from
  what the code does. Never paste the engine output here: that would only measure that the engine
  agrees with itself.
- `expected-absent.json`: `[ { "from": "...", "to": "..." } ]`, edges that must not exist (calls the
  code does not make, such as a method of the caller's own class when the receiver has no type).

Recall of a fixture is the number of expected caller edges the engine returns as `resolved` edges
divided by the number of expected ones (2 decimals). An edge with `confidence` `inferred` does not
count, and neither do the `unresolvedCalls`. A forbidden edge counts at any confidence.

### Inferred callers

An expectation the engine can only infer from a framework convention (a Laravel event dispatch reaching its
listener) goes in the optional `expected-inferred.json`, same shape as `expected-callers.json`. It is measured
apart: the engine must return an edge with `confidence` `inferred` for each pair. It never counts in `recall`,
which stays "found as `resolved`". `composer recall` prints it in the `inferred (found/expected)` column, and
`baseline.json` stores the minimum as `inferred` (required when the fixture has the file).

## Ratchet

`tests/fixtures/recall/baseline.json` stores, per fixture, the minimum `recall` and the maximum number
of `forbidden` edges. `tests/Recall/CallerRecallTest.php` fails when a fixture is below its recall or
above its forbidden count, and when a fixture has no baseline entry. The numbers only move in the
good direction:

- An engine change that finds more callers: raise `recall` in the same commit.
- A forbidden edge removed: lower `forbidden`.
- Never lower `recall` or raise `forbidden` to make a test pass; fix the regression.

Low numbers today are expected (receiver typed only by a method parameter,
CodeIgniter `$this->load->library()`, TypeScript `this.method()` are not resolved yet). The
`typescript-plain` baseline allows one forbidden edge, a known defect: the TypeScript parser attributes
every imported function call of a file to the first node of that file (`TypeScriptParser`, post-pass
emitting `import_call` edges).

## Commands

```bash
composer recall                              # table: fixture, expected, found, recall, baseline, forbidden, status
vendor/bin/phpunit tests/Recall              # the ratchet; also part of composer test
```

To add a case, add the code to a fixture (or create one; the directory name is the key in
`baseline.json`), write the expectations by hand, run `composer recall` and record the measured value
in `baseline.json` only after checking that each missing edge is a real engine limit and not a typo
in an ID.
