# Docker

Use Docker when you want to run Flow Engine without installing PHP and Composer locally.

The image runtime tracks the project requirement in `composer.json`: PHP 8.3+.

Get the image of a release:

```bash
docker pull ghcr.io/rborges/flow-engine:4.49.0
docker tag ghcr.io/rborges/flow-engine:4.49.0 flow-engine
```

To update, repeat with a newer [release](https://github.com/rborges/flow-engine/releases). The image is for x86-64.
On ARM, build it from GitHub, without a clone:

```bash
docker build -t flow-engine "https://github.com/rborges/flow-engine.git#v4.49.0"
```

From a clone of the repository, use `docker build -t flow-engine .`.

## Windows PowerShell

Analyze a project:

```powershell
docker run --rm -v "C:\dev\my-app:/workspace:ro" flow-engine analyze /workspace
docker run --rm -v "C:\dev\my-app:/workspace:ro" flow-engine metrics /workspace
docker run --rm -v "C:\dev\my-app:/workspace:ro" flow-engine context /workspace --minimal
```

Analyze the current directory:

```powershell
docker run --rm -v "${PWD}:/workspace:ro" flow-engine analyze /workspace
```

Start the local API:

```powershell
docker run --rm -p 8080:8080 -v "C:\dev\my-app:/workspace:ro" flow-engine api /workspace --host=0.0.0.0 --port=8080
Invoke-RestMethod http://127.0.0.1:8080/health
```

## Linux/macOS

Analyze the current directory:

```bash
docker run --rm -v "$PWD:/workspace:ro" flow-engine analyze /workspace
```

Export context:

```bash
docker run --rm -v "$PWD:/workspace:ro" flow-engine context /workspace --minimal
```

Start the local API:

```bash
docker run --rm -p 8080:8080 -v "$PWD:/workspace:ro" flow-engine api /workspace --host=0.0.0.0 --port=8080
curl http://127.0.0.1:8080/health
```

## Docker Compose

The repository includes a Compose file for local API testing:

```bash
mkdir -p workspace state
# Put the project you want to analyze inside ./workspace before starting the API.
docker compose up --build
```

Then open:

```text
http://127.0.0.1:8080/health
```

The Compose service mounts:

- `./workspace` as the read-only analyzed project path.
- `./state` as Flow Engine's writable local state directory.

Both directories are local runtime data and are ignored by Git.

## MCP server and the analysis cache

The image keeps its state in `/state`. A throwaway container (`--rm`) loses it on exit, so every run repeats
the cold analysis. Mount a volume to keep it:

```bash
docker run --rm -i -v flow-engine-my-app:/state -v "${PWD}:/workspace:ro" flow-engine mcp
```

The same volume works for the CLI commands. Use one volume per project: the state is kept by path, and two
projects mounted as `/workspace` would share their snapshots. In Git Bash on Windows, `$PWD` is not a path that
Docker can mount: use PowerShell. To configure an MCP client or run as your user, see
[mcp.md](mcp.md#run-with-docker).

## Notes

- Mount analyzed projects read-only. Only `init` needs a writable mount, to create `flow-engine.json`.
- `snapshot` and `cleanup` work on `/state`: mount the volume above, or the snapshot is lost with the container.
- The Compose service includes a healthcheck and bounded JSON-file logs for local API testing.

## Published image

Each release publishes `ghcr.io/rborges/flow-engine:<version>` and `:latest`, built from this `Dockerfile` (see [releasing](maintainers/releasing.md)):

```bash
docker run --rm -v "${PWD}:/workspace:ro" ghcr.io/rborges/flow-engine:<version> analyze /workspace
```
