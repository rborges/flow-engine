# Configuration

Flow Engine reads `flow-engine.json` from the project being analyzed. This file tells the engine what to scan, how to resolve symbols, and how your code maps to architectural layers.

Without the file, the CLI and the HTTP API analyze the project with the configuration `init` would create, kept in memory, and warn about it. The MCP server has its own inference (see [MCP](mcp.md)). Create the file to choose the folders and to set layers, entrypoints and the other options.

Create one on Windows PowerShell:

```powershell
php .\bin\engine.php init C:\dev\my-app
```

Create one on Linux/macOS:

```bash
php bin/engine.php init /home/me/my-app
```

`init` writes a minimal, valid file for the detected project type (Composer, Flutter, Python or TypeScript/JavaScript). For Composer projects `scan.include` is built from the `autoload.psr-4` and `autoload.classmap` roots of `composer.json` plus the `app` and `application` folders that contain PHP, and `routes` and `config` when there already is such a root (without any root, `src` if it exists, else `.`); an analysis warns when a `psr-4` root is outside `scan.include`. In a repository with more than one language marker, `context.type` follows the main language (`composer` > `typescript` > `python`) and `scan.extensions` lists every extension found in the scanned roots. Without any marker (`composer.json`, `package.json`, `requirements.txt`...), the source files decide: PHP when there is any `.php`, else the most common language, with the extensions of the others kept; an empty folder gets the Composer template.

## Minimal File

Three fields are required: `version`, `context.type`, and `scan.include`. A typical PHP project looks like this:

```json
{
  "version": "1.0",
  "context": {
    "type": "composer",
    "autoload": "vendor/autoload.php"
  },
  "scan": {
    "include": ["src"],
    "exclude": ["vendor", "tests"],
    "extensions": ["php"]
  }
}
```

A Python or TypeScript project:

```json
{
  "version": "1.0",
  "context": { "type": "typescript" },
  "scan": {
    "include": ["src"],
    "exclude": ["node_modules", "dist", "build", "coverage", "tests"],
    "extensions": ["ts", "tsx"]
  }
}
```

## Fields

### Required

- `version`: configuration schema version. Must be `"1.0"`.
- `context.type`: project context. Use `composer` for PHP projects, `flutter` for Flutter projects, `python` for Python projects, `typescript` for TypeScript/JavaScript projects, `go` for Go modules or `dart` for Dart packages that are not Flutter apps. `python`, `typescript`, `go` and `dart` are static-only: nothing from the project is loaded. `init` writes `go` when it finds `go.mod`, `dart` for a `pubspec.yaml` in a subfolder and `flutter` for one at the root.
- `scan.include`: directories to scan inside the analyzed project.

### Optional

- `context.autoload`: path to a Composer autoloader, for example `vendor/autoload.php`. Static analysis never loads it; only `inputs` and `run-guided`, which reflect on or execute project code, do. When `null` or omitted, those commands fall back to `vendor/autoload.php` if it exists.
- `scan.exclude`: directories or files to ignore. Default: none for Composer projects; Flutter projects (`context.type: flutter`) fall back to Flutter-specific exclusions (`.dart_tool`, `.pub-cache`, `build`, ...).
- `scan.extensions`: file extensions to parse (not language names). Default: `["php"]` for Composer projects; Flutter projects default to `["dart"]`, plus `"py"` when a `backend/app` directory exists; `python` defaults to `["py"]`, `typescript` to `["ts", "tsx", "js", "jsx"]`, `go` to `["go"]` and `dart` to `["dart"]`.
- `architecture.layers`: named layers mapped to namespace prefixes (see below).
- `snapshots.keep`: maximum number of labeled snapshots to keep (integer, minimum 1). Omit for unlimited.
- `nodes.visibility`: node visibility policy, with `default` (`public` or `hidden`) and `rules` (`[{ "match": "...", "visibility": "..." }]`).
- `entrypoints.patterns`: extra class or method name patterns that should never be reported as orphans.
- `includeTests`: `true` also parses the root test folders (`tests` and `test`, even when `scan.exclude` lists them) in a second graph, only to find callers from test code; `flow_impact` and `impact-report` then add `productionCallers` and `testCallers` (see [mcp](mcp.md#test-callers)). Default `false`. Test code never enters the production graph: nodes, edges, `fanIn`, orphans and hotspots are the same with the option on or off. The second graph is not cached, so each call that needs it parses the project again, reporting its progress like the first one (`notifications/progress` in MCP, stderr in the CLI). Flutter projects already scan `test` and `integration_test` by default, so their tests are part of the production graph.
- `entrypoints.externalCallers`: routes (`"POST /webhooks/pix"`, `"/status"`) or node ids called only by other systems, as strings or `{ "target": "...", "caller": "..." }`. Matching orphan candidates are reported in `suppressedOrphans` with the caller as evidence; an invalid entry is listed in `unresolvedExternalCallers` with `error` instead of failing the analysis (see [Analysis tools](analysis-tools.md#orphans)).

## Architecture Layers

`architecture.layers` maps a layer name to one or more **namespace prefixes**. Flow Engine uses it to classify nodes into layers and report dependencies that cross layer boundaries.

```json
{
  "version": "1.0",
  "context": { "type": "composer", "autoload": "vendor/autoload.php" },
  "scan": { "include": ["src"], "exclude": ["vendor", "tests"], "extensions": ["php"] },
  "architecture": {
    "layers": {
      "Domain": ["App\\Domain\\"],
      "Application": ["App\\Application\\"],
      "Infrastructure": ["App\\Infrastructure\\"]
    }
  }
}
```

Then run:

```bash
php bin/engine.php architecture <project>
php bin/engine.php architecture-gate <project> --fail-on=any
```

`architecture` reports how nodes are distributed across the configured layers and which dependencies cross between them. `architecture-gate` turns that into a CI-friendly pass/fail check.

## Secrets

LLM providers are optional and configured only through environment variables. Core analysis, API, MCP, and context export work without them.

Do not store API keys, tokens, or machine-specific secrets in `flow-engine.json`.
