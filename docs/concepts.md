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
In Python, when module functions of the same name are HTTP routes, the last one keeps the plain ID and
each earlier one is qualified by method and path, for example `python:main@POST:/first::handler`
(`#2`, `#3`... when routers of the file share both).
TypeScript namespaces use an explicit identity boundary, for example
`typescript:src.client.~namespace~.Api.Internal.Client::fetch`. This keeps namespace segments
distinct from file and directory segments. Literal `.`, `~`, and `%` characters inside a path
segment are encoded as `%2E`, `%7E`, and `%25`; this also distinguishes `a.b/c.ts` from
`a/b.c.ts`. TypeScript IDs containing dotted filenames therefore change after this release.
Go escapes every non-alphanumeric byte of a path segment as `_XX` (`my-app` is `my_2Dapp`). The encoding
lives in one place, `NodeIdCodec`, with the inverse for both languages (`decode(encode(x)) === x`); the ID
format itself does not change. `flow_find` matches the decoded form too, so `user.service` finds
`typescript:src.user%2Eservice.UserService::getUser`, which is still the ID returned.

A Python class that no `__init__` of the project constructs (a pydantic schema, dataclass, enum or exception) is
a node of type `class`, `python:app.schemas.Order::__class`: the target of `Order(...)`. It never appears as an
orphan, an entrypoint, a hotspot or a complexity entry. Only `Order(...)` inside a function or script is a link to
it: an annotation, inheritance, the class passed by name, `Order.model_validate(x)`, `cls(...)` and a construction in
a class body or at the top of a module that is not a script are not, so an empty `flow_impact` does not prove that
the class is unused.

## Edge

An edge is a relationship between nodes: calls, framework entrypoints, route links, HTTP calls, imports, and other detected dependencies.

Every edge carries a `confidence`:

- `resolved` (default): the target follows from the code (declared type, `new`, `$this`).
- `inferred`: the target was deduced from class hierarchy or a framework convention, without an explicit type.

### How the PHP analyzer types a receiver

`$x->m()` becomes an edge when the analyzer knows the class of `$x`:

- `$this`, `new Foo()` and `$v = new Foo()`.
- A typed parameter of any method or free function: `handle(Mailer $m) { $m->send(); }` links `handle` to `Mailer::send` (`resolved`). `?Mailer` and `Mailer|null` count; `self` and `parent` resolve to the class and its parent; builtin types (`int`, `string`, `array`, ...) are ignored. The type lasts until the end of that method. A variable reassigned loses its type from that point on: `$m = $other` (untyped), `foreach ($items as $m)` (value and key, also `[$a, $b]` patterns), `[$m] = $pair`/`list($m) = ...`. `catch (FooException $e)` gives `$e` that class (`inferred` for `catch (A | B $e)`).
- Closures and arrow functions open a scope. A `function (...) use ($m) {...}` sees only the variables it imports with `use` (by value or reference) and its own typed parameters; an untyped parameter has no type and hides an outer variable of the same name. An `fn(...) =>` sees every outer variable, but its parameters (typed or not) shadow them. When the closure ends the outer variables are back (a `use (&$x)` variable that the closure rebound is dropped). An anonymous class inside a method does not erase what the method and the enclosing class know.
- A typed property: `private Mailer $mailer;` (also `?Mailer` and constructor promotion) types `$this->mailer`, wherever the declaration sits in the class. An untyped property gets its type from the assignments of the class (`$this->b = $this->a`, `$this->x = $typedParam`, `$this->x = new Foo`), read when the class is entered, so the order of the methods does not matter: when every assignment gives the same class the type is `resolved`; when they differ (`Mailer` in one method, `Logger` in another) the property has one `inferred` edge per candidate class. A declared type is never replaced by an assignment.
- A union or intersection type (`Mailer|Logger`), and `Mailer|string` (the code admits it is not a `Mailer`), give one `inferred` edge per class; a class that is not in the project produces no edge. An `inferred` type never becomes `resolved` by being copied (`$x = $this->mailer`) or used in a callable (`[$x, 'send']` gives an `inferred` `via_callable` edge). `[$this->a->b, 'm']` and `[$x->prop, 'm']` have no known class and give no edge.
- CodeIgniter: `$this->load->library('mailer')` types `$this->mailer`, and `$this->load->model('user_model')` types `$this->user_model`, with the class of the same name (global namespace, case-insensitive; `ucfirst` of the last path segment). The alias goes in the third argument of `library()` and the second of `model()`; both accept a list (`['cart', 'mailer' => 'mail']`, name => alias). The whole class is read when it is entered, so the load may come in any method, before or after the use, and a copy (`$this->channel = $this->mailer`) carries the type in any order. A property with a declared or assigned type keeps it. The edge is `inferred` (a naming convention, not a type) and exists only when that class is a node of the project.

Not typed yet: `foreach` and `list()` variables (they only lose their old type), properties declared in a parent class or trait of another file, and docblock `@var`/`@param` types. Those calls stay unresolved.

### Event listener edges

Laravel dispatches an event without calling its listener, so the engine joins the two. An `event_listener` edge goes from the method that dispatches an event to the listener method that handles it, with `confidence: inferred` (a framework convention, not a call in the code) and the event name in the edge `method`. Dispatch sites: `event(new E)`, `E::dispatch(...)` (also `dispatchIf` and `dispatchUnless`), `Event::dispatch(new E)` and `$dispatcher->dispatch(new E)` when `$dispatcher` is typed as an event dispatcher (`Illuminate\Contracts\Events\Dispatcher`, `Illuminate\Events\Dispatcher`, or an `EventDispatcherInterface`); the event may be a `new` expression, a typed variable or parameter, or a literal event name. Listener registrations: `Event::listen(E::class, L::class)`, `Event::listen(E::class, [L::class, 'method'])` (and `'L@method'`), the `$listen` property of a class named `*EventServiceProvider`, and listeners found by convention: a `handle*` or `__invoke` method of a class under a `Listeners` namespace whose first parameter is typed with the event class. A listener without a method name is `L::handle`, or `L::__invoke` when there is no `handle`.

One edge is created per dispatching method and listener, in registration order: listeners found by convention first (by file path), then `$listen`, then `Event::listen()` calls, each in file order, as Laravel runs them; a listener reached twice counts once, at its first place. An event nobody dispatches in the analyzed code, or a listener that is not a node of the project, produces no edge. Because the edge is `inferred`, it never counts in `fanIn` and a listener that only an event reaches is still reported by `orphans` as a candidate that is not `safeToRemove`. `flow_impact` of a listener lists the dispatching method in `inferredCallers` and adds `siblingListeners`, see [mcp](mcp.md#caller-evidence).

### Polymorphic call edges

A call on an interface method or an abstract method (`handle(Channel $c) { $c->deliver(); }`, `$this->render()` inside an abstract class) stays a `resolved` edge to the declared method. Each implementation found through the class hierarchy (`implements` and `extends`, transitively, across files) also gets a `via_interface` edge from the same caller, with `confidence: inferred`, the method name and the line of the call. An abstract override is skipped (it has no body), and a caller that already has an edge to the implementation gets no second one. Only interface and abstract targets fan out: a call on a concrete method (`(new Base())->foo()`, or `Base $b; $b->foo()` where `Base::foo` has a body) never reaches the overrides.

A `via_interface` edge is caller evidence only: `flow_impact` of an implementation lists the call sites in `inferredCallers` and sets `fanInIsLowerBound`, and `orphans` never reports such an implementation as `safeToRemove`. It counts in neither `fanIn` nor `fanOut` (also in `flow_context` hotspots and symbol lookup), is not a dependency for architecture rules (reaching an implementation through its interface is dependency inversion), the SRP check, the phase order of a large-scale refactor simulation or cycles, and is not counted in `project.callResolution` (the call it comes from already is). PHP only; an interface that extends another interface is not followed yet.

### Unresolved calls

A method call whose receiver the analyzer cannot type (`$m->send()` with an untyped `$m`, `$this->mailer->send()` with an untyped property, `client.send()` with an untyped TypeScript or JavaScript parameter) is not an edge. It is recorded as an unresolved call with the calling node, method name, file, line and receiver text. A dynamic name (`$obj->$name()`) is recorded with a `null` method name and matches no target. Unresolved calls never enter cycles, paths, `fanOut` or the appmap. Flow Engine no longer links an untyped `$this->prop->m()` to a method of the same class.

### How the TypeScript and JavaScript analyzer resolves a call

A call belongs to the method, function or arrow property whose body contains it (by the line range of the node), never to the first node of the file. What becomes an edge:

- `this.method()` links to the method of the class that contains the call (`resolved`). A method the class does not declare links to the nearest declaration up its `extends` chain when the base classes are in the project (same file, relative or `@/` import, `ns.Base` of a namespace import, also through a barrel), `resolved`; `super.method()` links to the base class the same way. A receiver typed by a class (`param: Repo`) follows the same chain. A concrete receiver never fans out to the overrides of subclasses. Without a project base class (`extends Component` from a package, `extends mixin(A)`) the call stays unresolved.
- A receiver typed by an interface (`notifier: Notifier`, declared in the same file or imported, also through a barrel) gives one `via_interface` edge with confidence `inferred` to the method of each class that implements it: a class that declares `implements Notifier` or `implements` an interface that `extends Notifier`, and the subclasses of those classes (their own override, or the inherited method). As in PHP, these edges are not counted in `fanIn`, are listed in `inferredCallers` and keep an orphan from being `safeToRemove`. Only declared heritage counts: a class that matches the interface structurally without `implements` is not reached. An interface with no implementation in the project leaves the call unresolved.
- `this.prop.method()`, `param.method()` and `local.method()` link to the method of the declared class of the receiver when it is a class of the same file, or a class imported from another file of the project (`resolved`, once the target method is a node). The type comes from a constructor parameter with a modifier (`constructor(private repo: Repo)`), a typed property (`private repo: Repo;`, `repo!: Repo`), a typed parameter, `const x: Repo` or `const x = new Repo()`. A union of classes, a function or object type, an `any` or a missing type has no class: the call is unresolved.
- `fn()` of a symbol imported from a relative or `@/` module links to the node it exports (`resolved`); `ns.fn()` of `import * as ns` too; `Repo.create()` on an imported class links to its method `create` (`resolved`), while `new Repo()` links to `Repo::constructor` (`resolved`) when the class declares a constructor, in the same file or in the imported module, and to nothing otherwise (instantiating a class with no declared constructor is not a lost call; it never links to an arbitrary method). A symbol a barrel file re-exports (`export { X } from './x'`, `export { X as Y } from './x'`, `export * from './x'`, also through other barrels, and `./dir` reaching `dir/index.ts`) is followed to its declaration; a re-export that reaches two different nodes proves nothing and stays unresolved. A parameter or local with the same name hides the import. Calls written on the declaration line itself (`export function f() { g(); }`, `go() { this.helper(); }`) are read; the declared name is not.
- Calls on a global or a library type (`console.log`, `JSON.stringify`, `string`, `Array<T>`, a receiver typed by an npm import) are outside the application: they are neither an edge nor an unresolved call. A call on the result of another call (`build().then(...)`) is not counted.

An edge is never created to an id that is not a node. An import of a symbol that the project does contain but that does not resolve to a node (a method no class of the chain declares, a re-export that is not followed) is an unresolved call with its line; an import of a module the project does not contain produces nothing. `callResolution` reports `unresolvedTracked: true` for `typescript` and `javascript`; the language of an unresolved call is `typescript` for `.ts`/`.tsx` and `javascript` for `.js`/`.jsx`. Not resolved: `new Sub()` of a class that only inherits its constructor (no edge to the base constructor), static methods inherited by `Sub.create()`, interfaces declared inside a `namespace`, JSX component usage, and `this.x = new Foo()` assignments without a declared type. Barrel forms that are not followed: `export * as ns from`, `export { default } from` / `export { default as X } from`, a local re-export of an import (`import { X } from './x'; export { X };`), `export default X` of an imported binding, and a re-export from a package.

`export default class Foo` and `export default abstract class Foo` are nodes with their methods like `export class`; `export { Foo as Bar } from './x'` creates no node; `satisfies` does not affect detection. An anonymous `export default class {}` stays a parse diagnostic.

A method call whose receiver the analyzer cannot type (`$m->send()` with an untyped `$m`, `$this->mailer->send()` with an untyped property; in Python `client.save()` with an unannotated parameter) is not an edge. It is recorded as an unresolved call with the calling node, method name, file, line and receiver text. A dynamic name (`$obj->$name()`) is recorded with a `null` method name and matches no target. Unresolved calls never enter cycles, paths, `fanOut` or the appmap. Flow Engine no longer links an untyped `$this->prop->m()` to a method of the same class.

### What the Python analyzer resolves

The Python parser reads files line by line (no AST) and resolves a call to an edge only when it can prove the receiver:

- `self.m()`, `cls.m()`, `super().m()` and methods inherited from a parent class of the project.
- A constructed instance (`Repo().save()`, `pkg.Repo().save()`), a class (`Repo.build()`), a typed parameter (`repo: Repo`, `Optional[Repo]`), a local assigned from a constructor (`repo = Repo()`) or annotated (`repo: Repo = load()`), a module-level instance (`repo = Repo()` at the top of the file) and an attribute typed by `self.repo = Repo()`, by an annotation or by a typed parameter (`self.repo = repo`).
- A local assigned from a project function or method with an annotated return (`user = repo.find(1)` with `def find(...) -> User`; also `"User"`, `Optional[User]`, `User | None`).
- `Order(...)`: the `__init__` of the class or of a project parent, else the `class` node of `Order`.
- Functions and classes of imported project modules (absolute, relative, `import pkg.sub`, parenthesized lists), including a class a package `__init__.py` re-exports (`from .store import Catalog`).
- A name bound again by a `for` target, `with ... as`, `except ... as`, tuple unpacking, a comprehension (only on its line) or a plain assignment loses its type.

Anything else is an [unresolved call](#unresolved-calls) (`language: "python"`, `receiver` is the text left of the dot, strings blanked), never an edge to a homonymous method: an unannotated parameter, a call result (`get_repo().save()`), `getattr(...)`, a loop variable, an untyped `self.attr`. A receiver of a known external type is not reported: builtin values (`[]`, `""`, `dict()`), builtins (`str(x).lower()`) and imports that do not resolve to a project file (`os.path.join`, `json.dumps`, `Path(x).read_text()`). Because `callResolution.unresolvedTracked` is `true` for Python, a high `unresolvedRatio` there means `fanIn` and orphan results are weak.

A method of a native collection or string (`items.append(x)`, `d.get(k)`, `text.split()`) on a receiver with no declared type (an unannotated parameter, a loop variable) counts as an unresolved call: the analyzer does not guess the type from the method name, so a script full of those has a high `unresolvedRatio` that says nothing about project calls. Annotating the parameter (`items: list[str]`) or building the value in the function (`items = []`) removes it.

Imports resolve only to files of the analysis (`scan.include` and `scan.exclude`): a module outside the scan has no node, so a call into it is unresolved, not an edge. Limits: a return annotation types only the variable it is assigned to (`get().save()` stays unresolved), no `typing` aliases, no decorators that change a signature, no dynamic dispatch.

#### Script entrypoints

A Python repository of scripts has no route decorator. The entrypoint is the module a container runs: a `Dockerfile` `CMD` or `ENTRYPOINT` (`python worker.py`, `python -m pkg.worker`, `sh -c "python worker.py"`, exec or shell form, last build stage) or a `docker-compose*.yml` service `command:` or `entrypoint:`. Flow Engine marks the node `python:<module>::__main__` with `entrypoint_type: script`, and every call at the top level of that module (`while True:` bodies, plain calls, `if __name__ == "__main__":`) is an edge from it. The same node exists for any module with an `if __name__ == "__main__":` block, with the calls of that block. A relative script path or `python -m module` runs from the WORKDIR of the final stage (the compose `working_dir` when present), and that container path is mapped back to the project through what puts files in the image: the `COPY`/`ADD` instructions and the compose bind mounts. `COPY . /app` with `WORKDIR /app/jobs` and `CMD ["python", "nightly.py"]` marks `jobs/nightly.py`; `COPY tool/ /app` with `WORKDIR /app` marks a file of `tool/`. With a WORKDIR the project root is never a fallback base: a `worker.py` at the root is not marked when the container runs `/app/jobs/worker.py`. When the path cannot be mapped (`COPY --from` another stage, an `ADD` of a URL or archive, a WORKDIR using a variable, nothing copying it) nothing is marked and the analysis carries a warning naming the Dockerfile or compose service, the command and the reason. Without a WORKDIR the build context and the project root are tried. The Dockerfile and compose walk happens only when `py` is among the scanned extensions, in one pass that honors `scan.exclude` and skips `.venv`, `venv`, `site-packages`, `node_modules` and any directory with a `pyvenv.cfg`. The container commands are read from files that are not scanned sources (`Dockerfile`, compose), so the set of modules they name is part of the analysis cache key. Not read: a YAML block scalar (`command: >`), a shell script that runs `python`, `uvicorn`/`gunicorn`/`celery` module paths.


### What the Go analyzer resolves

The Go parser reads files line by line (no AST). Only exported functions and methods (and `main` of `package main`) are nodes, so only calls to them can be edges (`go_call`, `resolved`, with the line):

- `Fn()` to an exported function of the same package, in any file of the same directory with the same `package` clause (an external `_test` package is a package of its own).
- `pkg.Fn()` to a function of a package imported from the module: the import path is mapped to a directory through the `module` line of the `go.mod` at the project root (`example.com/shop/billing` is `billing/`). The name is the import alias, or the last path element.
- `x.Method()` when `x` has a project type: the method receiver (`func (l *Ledger) X()` calling `l.Y()`), a typed parameter, `var x T`, `x := T{}`/`&T{}`/`new(T)`, `x := v.(T)`, `x := NewT()` or `x := pkg.NewT()` when the function declares its result type (positional for `a, err := ...`), and a struct field of a project type (`s.ledger.Record()`). Types of an imported package (`billing.Ledger`) count.

Anything else with an exported method name is an [unresolved call](#unresolved-calls) (`language: "go"`, `receiver` is the text left of the method): a receiver of unknown type (a `range` variable, a result of a project function without a declared type, an interface type, an embedded method), `pkg.Missing()` in a project package, and a package of the module that is outside the scan. Not reported: calls into packages outside the module (`fmt.Println`), receivers of an external or builtin type (`w http.ResponseWriter`, `x, err := os.Open(p)`), and lowercase method names (unexported, never a node). Because `callResolution.unresolvedTracked` is `true` for Go, a high `unresolvedRatio` means `fanIn` and orphan results are weak. Calls inside an unexported function belong to no node and are dropped. Not resolved: package-level variables, dot imports, parameters of a signature split over several lines, generic receivers.

Calls resolve only to Go files of the analysis, so a cached Go file is parsed again when any Go file of the scan, or `go.mod`, changes.

## Flow

A flow is the graph formed by nodes and edges.

Use `flow <path>` or `nodes <path>` to inspect it from the CLI.

## Metrics

Metrics measure graph shape: fan-in, fan-out, coupling, hotspots, and counts.

Hotspots are the nodes with risk level `HIGH` or `CRITICAL`. They are ordered by `complexityScore`, then `blastRadius`, then `fanIn` (all descending), then node id. An immutable copy method (a wither such as `withPrice()` or `withoutDeletedAt()`: named `with`/`without` + uppercase or `_`, it instantiates its own class and only reads its own class otherwise) has `immutableCopy: true` and is listed after every other hotspot, because its fan-out is the constructor arity, not logic. It still counts in `hotspotCount` and stays in `hotspots` and `topCoupled`; the Markdown of `metrics --context` and `flow_context` marks it `immutable copy`. Every metrics entry carries `immutableCopy`.

`fanIn` counts only `resolved` edges: it is the proven minimum number of callers, not the exact number. The `impact` command, `flow_impact`, `flow_risk` and the node lookup add the evidence `fanIn` leaves out:

- `inferredCallers`: nodes with an `inferred` edge to the target (a union type, a framework convention, an [event dispatch](#event-listener-edges) or a [call on an interface or abstract method](#polymorphic-call-edges)).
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
