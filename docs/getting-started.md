# Getting Started

Install Flow Engine once, then point it at the project you want to analyze.

In examples, replace:

- `C:\dev\my-app` with your project path on Windows.
- `/home/me/my-app` with your project path on Linux/macOS.

## Requirements

Choose one path:

- Docker (recommended): Docker Desktop on Windows/macOS or Docker Engine on Linux. No PHP and no clone.
- Composer: a project with PHP 8.3+.
- From source: Git, PHP 8.3+, and Composer.

No API key is required for the core CLI, context export, MCP server, or local API.

## Docker

Get the image, at a fixed version (x86-64; to build it on ARM, see [Docker](docker.md)):

```bash
docker pull ghcr.io/rborges/flow-engine:4.49.0
docker tag ghcr.io/rborges/flow-engine:4.49.0 flow-engine
```

Analyze a Windows project from PowerShell:

```powershell
docker run --rm -v "C:\dev\my-app:/workspace:ro" flow-engine analyze /workspace
docker run --rm -v "C:\dev\my-app:/workspace:ro" flow-engine context /workspace --minimal
```

Analyze a Linux/macOS project:

```bash
docker run --rm -v "/home/me/my-app:/workspace:ro" flow-engine analyze /workspace
docker run --rm -v "/home/me/my-app:/workspace:ro" flow-engine context /workspace --minimal
```

The commands in the next sections use `php bin/engine.php <command> <project>`. With Docker, run the same
command as below; the volume keeps the analysis cache and the saved baselines (use one per project):

```bash
docker run --rm -v "${PWD}:/workspace:ro" -v flow-engine-my-app:/state flow-engine <command> /workspace
```

## Composer

In the project you want to analyze:

```bash
composer require --dev rodrigoborges/flow-engine
vendor/bin/engine.php analyze .
vendor/bin/engine.php orphans . --audit
```

Where the next sections use `php bin/engine.php`, run `vendor/bin/engine.php`.

## Windows PowerShell

Install from source:

```powershell
git clone https://github.com/rborges/flow-engine.git
cd flow-engine
composer install
php .\bin\engine.php help
```

Analyze a project:

```powershell
php .\bin\engine.php init C:\dev\my-app
php .\bin\engine.php analyze C:\dev\my-app
php .\bin\engine.php metrics C:\dev\my-app
php .\bin\engine.php context C:\dev\my-app --minimal
```

## Linux/macOS

Install from source:

```bash
git clone https://github.com/rborges/flow-engine.git
cd flow-engine
composer install
php bin/engine.php help
```

Analyze a project:

```bash
php bin/engine.php init /home/me/my-app
php bin/engine.php analyze /home/me/my-app
php bin/engine.php metrics /home/me/my-app
php bin/engine.php context /home/me/my-app --minimal
```

## Inspect Findings

```bash
php bin/engine.php cycles <project>
php bin/engine.php architecture <project>
php bin/engine.php orphans <project> --audit
php bin/engine.php impact <project> "App\\Service\\OrderService::process"
php bin/engine.php change-risk <project> --node="App\\Service\\OrderService::process"
```

## Export Context For AI

```bash
php bin/engine.php context <project> --minimal
php bin/engine.php context <project> --entrypoint="App\\Service\\OrderService::process"
```

Use `--minimal` when you want compact context to paste into an AI assistant. Use MCP when the assistant should inspect the project through tools.

## Save A Baseline

```bash
php bin/engine.php snapshot <project> --save=before-change
php bin/engine.php snapshot <project> --compare=before-change
php bin/engine.php architecture-gate <project> --baseline=before-change --fail-on=new
```

When contributing to Flow Engine itself, save the main-branch baseline before editing and run the
PR gate after the change:

```bash
composer gate:baseline
composer gate:pr
```

A snapshot records `analyzerSchemaVersion`, the node-id format version (`NodeIdFormat::VERSION`) of the engine that saved it; it changes only when the ID format changes, not with cache changes. When a
release changes how node IDs are written (for example TypeScript and Go IDs in 4.x), baselines saved
before it cannot be compared: node IDs would all differ and the report would read as everything
removed and added. `architecture-gate --baseline` and `drift` then fail with exit code 1, and
`snapshot --compare` prints `WARNING:` on stderr, returns `"comparable": false` with the reason in
`warnings`, and leaves the diffs empty. The message names the fix:

```text
baseline `<label>` saved with node-id format `<v|none>`, current `<w>`; save it again with `composer gate:baseline`
```

Baselines saved before this field existed show `none` and must be saved again too.

Snapshots and caches live in the user state directory, not inside the analyzed project. Cache
validity follows file content and the complete graph-producing implementation, so a same-size edit
with a restored timestamp is still detected. If project sources change while analysis is running,
the result is rejected instead of being published under metadata for different content.

## Next Steps

- [CLI commands](CLI_COMMANDS.md)
- [MCP server](mcp.md)
- [Configuration](configuration.md)
- [Docker](docker.md)
