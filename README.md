<p align="center">
  <img src="docs/assets/flow-engine-logo-text.svg" alt="Flow Engine" width="620">
</p>

<p align="center">
  <strong>Local dependency graph and factual context for AI-assisted software work.</strong>
</p>

<p align="center">
  <a href="docs/README.md">Documentation</a> |
  <a href="docs/CLI_COMMANDS.md">CLI</a> |
  <a href="docs/mcp.md">MCP</a> |
  <a href="docs/docker.md">Docker</a> |
  <a href="docs/configuration.md">Configuration</a> |
  <a href="public-api.md">Public API</a> |
  <a href="ROADMAP.md">Roadmap</a>
</p>

<p align="center">
  <strong>MIT | PHP 8.3+ | MCP server | Docker | Local first</strong>
</p>

Detailed documentation lives in [docs/](docs/README.md).

<p align="center">
  <img src="docs/assets/flow-engine-graph.svg" alt="Flow Engine dependency graph" width="860">
</p>

**Flow Engine** analyzes a codebase on your machine and turns it into graph facts an AI assistant can trust: files, symbols, dependencies, cycles, impact, risk, architecture rules, orphan candidates, bug patterns, snapshots, and compact context exports.

The core is local-first. CLI analysis, MCP tools, Docker usage, the read-only API, reports, and context exports work without telemetry, accounts, or required API keys.

## Why Flow Engine

AI coding tools work better when they start from deterministic codebase facts instead of broad file dumps or guesses.

Use Flow Engine to:

- Give an AI assistant grounded context before code changes.
- Find cycles, hotspots, orphan candidates, and architecture violations.
- Estimate impact and risk for a class, method, route, command, or module.
- Enforce local architecture rules in CI.
- Expose local graph tools through MCP.

## What It Includes

| Area | Included |
| --- | --- |
| Engine | Static analysis, graph construction, metrics, cycles, impact, risk, architecture checks, orphan detection |
| Languages | PHP, TypeScript, JavaScript, Python, Go, Dart, and Blade |
| Interfaces | CLI, MCP server, local read-only HTTP API, Docker |
| AI context | Minimal/full context exports, entrypoint-focused context, reports, Mermaid output |
| Change tracking | Snapshots, compare, drift, cleanup, architecture gate |
| Privacy | No required remote service, API key, telemetry, or account system |

## Quick Start

You need Docker, and nothing else: no PHP, no clone, no configuration file. The commands are the same in
Linux, macOS and Windows PowerShell (not Git Bash).

Get the image once, at a fixed version:

```bash
docker pull ghcr.io/rborges/flow-engine:4.49.0
docker tag ghcr.io/rborges/flow-engine:4.49.0 flow-engine
```

Run it from the folder of the project you want to analyze. The project is mounted read-only:

```bash
docker run --rm -v "${PWD}:/workspace:ro" flow-engine metrics /workspace
docker run --rm -v "${PWD}:/workspace:ro" flow-engine cycles /workspace
docker run --rm -v "${PWD}:/workspace:ro" flow-engine context /workspace --minimal
```

The image is for x86-64; see [docs/docker.md](docs/docker.md) to build it on ARM, and for updates, the analysis cache, Docker Compose and the local API.

## MCP Server

Flow Engine can run as a local MCP server so compatible AI clients can inspect the codebase through tools instead of pasted reports. With the image above, add this to the MCP configuration of the client, with the path of your project:

```json
{
  "mcpServers": {
    "flow-engine": {
      "type": "stdio",
      "command": "docker",
      "args": ["run", "--rm", "-i", "-v", "/home/me/my-app:/workspace:ro", "-v", "flow-engine-my-app:/state", "flow-engine", "mcp"]
    }
  }
}
```

Inside the container the project is `/workspace`: that is the `project` the assistant passes to the tools. The `flow-engine-my-app` volume keeps the analysis cache; use one volume per project.

See [docs/mcp.md](docs/mcp.md) for setup, available tools, and the recommended AI workflow.

## Install With Composer

In a project with PHP 8.3+, as a development dependency:

```bash
composer require --dev rodrigoborges/flow-engine
vendor/bin/engine.php analyze .
vendor/bin/engine.php orphans . --audit
```

The package is [`rodrigoborges/flow-engine`](https://packagist.org/packages/rodrigoborges/flow-engine).

## Run From Source

With PHP 8.3+ and Composer:

```bash
git clone https://github.com/rborges/flow-engine.git
cd flow-engine
composer install
php bin/engine.php analyze <project>
php bin/engine.php orphans <project> --audit
```

Run the commands from the Flow Engine directory and replace `<project>` with the project you want to analyze. On Windows PowerShell, use `php .\bin\engine.php`. The committed `.mcp.json` starts the MCP server from source and reads the path of `bin/engine.php` from `FLOW_ENGINE_BIN`.

## Documentation Map

- [Getting started](docs/getting-started.md): first run on Windows, Linux/macOS, or Docker.
- [Overview](docs/overview.md): what Flow Engine does and where each interface fits.
- [CLI commands](docs/CLI_COMMANDS.md): command reference with common examples.
- [MCP server](docs/mcp.md): connect Flow Engine to MCP-compatible AI clients.
- [Docker](docs/docker.md): run analysis and the local API in containers.
- [Configuration](docs/configuration.md): `flow-engine.json` fields and examples.
- [Analysis tools](docs/analysis-tools.md): metrics, cycles, architecture, orphans, impact, risk, and reports.
- [Flow tracing](docs/flow-tracing.md): inspect dependencies around one node.
- [System diagrams](docs/system-diagrams.md): generate Mermaid diagrams and application maps.
- [Concepts](docs/concepts.md): glossary for graph terms.
- [Public API](public-api.md): local GET-only HTTP endpoints.

## Optional LLM Providers

The core does not need an LLM. Optional providers are configured through environment variables only:

```bash
export ANTHROPIC_API_KEY=...
export OPENAI_API_KEY=...
export OLLAMA_HOST=http://localhost:11434
export OLLAMA_MODEL=llama3.1
```

When these variables are absent, Flow Engine uses local context exports and deterministic reports.

## Development

```bash
composer install
vendor/bin/phpunit --no-coverage
php bin/quality-gate.php --mode=main
```

## Roadmap

Open source stays focused on the local engine, CLI, MCP, read-only API, Docker, parsers, graph, metrics, cycles, risk, impact, architecture checks, orphans, context exports, and local reports.

See [ROADMAP.md](ROADMAP.md).

## Contributing

Issues and pull requests are welcome. Good first contributions include parser coverage, documentation examples, bug fixtures, and focused tests for graph behavior.

Keep changes local-first, deterministic, and free of required remote services.

## Author

Flow Engine is created and maintained by [Rodrigo Borges](https://roborg.org), a software developer and architect from Brazil focused on codebase understanding, dependency graphs, refactoring, and AI-assisted software maintenance.

More context: [roborg.org](https://roborg.org) | [GitHub](https://github.com/rborges) | [LinkedIn](https://www.linkedin.com/in/rodrigo-borges-dev/)

## License

MIT. See [LICENSE](LICENSE).
