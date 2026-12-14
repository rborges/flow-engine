# Caller recall benchmark

`tests/fixtures/recall/<fixture>/` holds a minimal project per language or framework, plus what a
person reading the code knows about its calls:

- `flow-engine.json` and the source files, analyzed through the real engine (`Container`, no cache).
- `expected-callers.json`: `{ "<target node id>": ["<caller node id>", ...] }`, written by hand from
  what the code does. Never paste the engine output here: that would only measure that the engine
  agrees with itself.
- `expected-inferred-callers.json` (optional, same shape): callers known only by convention
  (CodeIgniter `load->library`, union types). The engine must return them as `inferred` edges; they
  count in the same recall.
- `expected-absent.json`: `[ { "from": "...", "to": "..." } ]`, edges that must not exist (calls the
  code does not make, such as a method of the caller's own class when the receiver has no type).

Recall of a fixture is the number of expected caller edges the engine returns with the expected
confidence (`resolved` for `expected-callers.json`, `inferred` for `expected-inferred-callers.json`)
divided by the number of expected ones (2 decimals). An `inferred` edge never satisfies
`expected-callers.json`, and the `unresolvedCalls` count for nothing. A forbidden edge counts at any confidence.

### Inferred callers

`expected-inferred-callers.json` is the only mechanism for callers the engine can only infer from a
convention: CodeIgniter `load->library`, union types, Laravel event dispatch reaching its listener, a
call on a PHP interface or abstract method reaching its implementations (`php-plain`, `Polymorphism.php`,
which also forbids the fan-out of a call on a concrete method), and a TypeScript receiver typed by an
interface reaching each implementation (`via_interface`).
Its pairs count in the same `expected`, `found` and `recall` as `expected-callers.json`, and only an
edge with `confidence` `inferred` satisfies them. `composer recall` also prints the `inferred
(found/expected)` column, which counts just the pairs of this file; it is informational and has no
baseline of its own.

## Ratchet

`tests/fixtures/recall/baseline.json` stores, per fixture, the minimum `recall` and the maximum number
of `forbidden` edges. `tests/Recall/CallerRecallTest.php` fails when a fixture is below its recall or
above its forbidden count, and when a fixture has no baseline entry. The numbers only move in the
good direction:

- An engine change that finds more callers: raise `recall` in the same commit.
- A forbidden edge removed: lower `forbidden`.
- Never lower `recall` or raise `forbidden` to make a test pass; fix the regression.

Low numbers are expected where a parser does not resolve a pattern yet (Python is at 0.83). `typescript-plain`
is at recall 1.00 with no forbidden edge: it covers `this.method()`, an imported call attributed to the method
that makes it, `this.prop.method()` through a constructor parameter property and a typed property,
`export default class`, an untyped receiver that must not become an edge, methods inherited from a base class
(imported, same file, two levels, `super.m()`), and an interface-typed receiver (through a barrel, with
`interface ... extends`, a subclass override) whose implementations are `inferred` callers, while a concrete
receiver does not fan out.

## Commands

```bash
composer recall                              # table: fixture, expected, found, recall, baseline, inferred (found/expected), forbidden, status
vendor/bin/phpunit tests/Recall              # the ratchet; also part of composer test
```

To add a case, add the code to a fixture (or create one; the directory name is the key in
`baseline.json`), write the expectations by hand, run `composer recall` and record the measured value
in `baseline.json` only after checking that each missing edge is a real engine limit and not a typo
in an ID.
