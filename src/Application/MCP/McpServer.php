<?php

namespace FlowEngine\Application\MCP;

use FlowEngine\Application\EngineVersion;
use FlowEngine\Application\MCP\Tool\McpToolUnit;
use FlowEngine\Application\MCP\Tool\McpTools;
use FlowEngine\Bootstrap\Container;

final class McpServer
{
    private const PROTOCOL_VERSION = '2025-03-26';
    private const SERVER_NAME      = 'flow-engine';
    private const SERVER_VERSION   = EngineVersion::VALUE;

    /** @var McpTool[] */
    private array $tools;

    /** Seconds between progress lines/notifications during a cold analysis. */
    private const PROGRESS_INTERVAL = 2.0;

    /** Client-supplied `_meta.progressToken` of the tools/call being served, if any. */
    private string|int|null $progressToken = null;

    private float $lastProgressAt = 0.0;

    private ?int $originalParent = null;

    private readonly EngineSourceWatch $source;

    public function __construct(?EngineSourceWatch $source = null)
    {
        $this->source = $source ?? EngineSourceWatch::ofEngine();
        Container::pinAnalysisSignature();
        $this->tools = $this->buildTools();
    }

    /**
     * Makes SIGTERM/SIGINT end the process even in the middle of an analysis. As PID 1 of a
     * container, a process without handlers ignores these signals. No-op without ext-pcntl.
     */
    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        $stop = static function (): never {
            exit(0);
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
    }

    /** Whether the original parent of this process is gone (reparented), meaning the client left. */
    private function clientGone(?int $originalParent): bool
    {
        if ($originalParent === null || !function_exists('posix_getppid')) {
            return false;
        }
        $current = posix_getppid();

        return $current !== $originalParent;
    }

    /**
     * Progress of a cold analysis: a throttled stderr line and, when the client sent a
     * progressToken, a `notifications/progress`. Never writes anything but JSON-RPC to STDOUT.
     * Also stops the work when the client has gone away.
     */
    private function reportAnalysisProgress(string $phase, int $done, int $total, ?int $originalParent): void
    {
        if ($this->clientGone($originalParent)) {
            exit(0);
        }

        $now = microtime(true);
        if ($phase === 'parse' && $now - $this->lastProgressAt < self::PROGRESS_INTERVAL) {
            return;
        }
        $this->lastProgressAt = $now;

        $progress = $phase === 'graph' ? max(0, $total - 1) : $done;
        $message = $phase === 'graph'
            ? sprintf('flow-engine: analysis: parsed %d files, building graph', $total)
            : sprintf('flow-engine: analysis: parsing files %d/%d', $done, $total);
        fwrite(STDERR, $message . "\n");

        if ($this->progressToken !== null) {
            $this->writeResponse([
                'jsonrpc' => '2.0',
                'method'  => 'notifications/progress',
                'params'  => [
                    'progressToken' => $this->progressToken,
                    'progress'      => $progress,
                    'total'         => $total,
                    'message'       => $message,
                ],
            ]);
        }
    }

    public function run(): void
    {
        $hasPosix = function_exists('posix_getppid');
        $originalParent = $hasPosix ? posix_getppid() : null;
        $this->originalParent = $originalParent;
        $this->installSignalHandlers();

        while (true) {
            if ($hasPosix) {
                $current = posix_getppid();
                if ($originalParent !== null && $current !== $originalParent) {
                    return;
                }
            }

            $read = [STDIN];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 1, 0);

            if ($ready === false) {
                return;
            }

            if ($ready === 0) {
                continue;
            }

            $line = fgets(STDIN);
            if ($line === false) {
                return;
            }

            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $message = json_decode($line, true);

            if ($message === null) {
                $this->writeResponse($this->errorResponse(null, -32700, 'Parse error'));
                continue;
            }

            $id       = $message['id'] ?? null;
            $response = $this->dispatch($message);

            if ($response !== null) {
                $this->writeResponse($response);
            }
        }
    }

    /**
     * Dispatch a decoded JSON-RPC message and return a response array or null
     * (notifications return null — no response is sent).
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    public function dispatch(array $message): ?array
    {
        $id     = $message['id'] ?? null;
        $method = $message['method'] ?? '';
        $params = $message['params'] ?? [];

        return match ($method) {
            'initialize'               => $this->handleInitialize($id),
            'initialized'              => null,
            'notifications/initialized' => null,
            'notifications/cancelled'  => null,
            'ping'                     => $this->respond($id, (object) []),
            'tools/list'               => $this->handleToolsList($id),
            'tools/call'               => $this->callTool($id, $params),
            default                    => $id === null
                ? null
                : $this->errorResponse($id, -32601, "Method not found: {$method}"),
        };
    }

    // -------------------------------------------------------------------------
    // Handlers
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function handleInitialize(mixed $id): array
    {
        return $this->respond($id, [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities'    => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name'    => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => 'Flow Engine indexes structure across PHP, Python, TypeScript/JavaScript, Go, Dart, and Blade — its own implementation language (PHP) is incidental and does not constrain target projects. Node IDs use one of two shapes: PHP emits `Namespace\\Class::method` with no prefix; every other code language prefixes the id with `<lang>:<module.path>[.<Class>]::<member>`. Examples (taken from real analyzers): `typescript:user%2Eservice.UserService::getUser`, `typescript:helpers::formatDate`, `python:App.src.sample::a`, `python:App.src.sample.C::m`, `go:main::Hello`, `go:~path~.users.UserService::GetUser`, `dart:lib.presentation.bloc.library_bloc::module`. Blade templates appear only as edge sources (`blade:livewire.backup.b2-manager` style) — they have no standalone nodes, so node-only tools (`flow_impact`, `flow_risk`, `flow_refactor_plan`) reject `blade:` ids. Always call `flow_map` first to see the exact IDs in the analyzed project; never invent identifiers.',
        ]);
    }

    /** @return array<string, mixed> */
    private function handleToolsList(mixed $id): array
    {
        $tools = array_map(
            fn(McpTool $t) => [
                'name'        => $t->name,
                'description' => $t->description,
                'inputSchema' => $t->inputSchema,
                'annotations' => $t->annotations,
            ],
            $this->tools
        );

        return $this->respond($id, ['tools' => $tools]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolCall(mixed $id, array $params): array
    {
        $name = $params['name'] ?? '';
        $args = $params['arguments'] ?? [];

        $tool = null;
        foreach ($this->tools as $t) {
            if ($t->name === $name) {
                $tool = $t;
                break;
            }
        }

        if ($tool === null) {
            return $this->respond($id, [
                'isError' => true,
                'content' => [['type' => 'text', 'text' => "Unknown tool: {$name}"]],
            ]);
        }

        // Validate required parameters
        $required = $tool->inputSchema['required'] ?? [];
        foreach ($required as $param) {
            if (!isset($args[$param]) || $args[$param] === '') {
                return $this->respond($id, [
                    'isError' => true,
                    'content' => [['type' => 'text', 'text' => "Missing required parameter: {$param}"]],
                ]);
            }
        }

        $token = $params['_meta']['progressToken'] ?? null;
        $this->progressToken = is_string($token) || is_int($token) ? $token : null;
        $this->lastProgressAt = 0.0;

        try {
            $text = ($tool->handler)($args);
            return $this->respond($id, [
                'content' => [['type' => 'text', 'text' => $text]],
            ]);
        } catch (\Throwable $e) {
            fwrite(STDERR, "Tool error [{$name}]: " . $e->getMessage() . "\n");
            return $this->respond($id, [
                'isError' => true,
                'content' => [['type' => 'text', 'text' => $e->getMessage()]],
            ]);
        } finally {
            $this->progressToken = null;
        }
    }

    /**
     * PHP loads classes on demand, so after an update on disk this process mixes old and new code:
     * its analyses stay out of the shared cache and the answer gets a notice, in its own block so
     * that the tool's text stays as it is.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(mixed $id, array $params): array
    {
        if ($this->source->changed()) {
            Container::isolateAnalysisCache();
        }

        $response = $this->handleToolCall($id, $params);

        if ($this->source->changed()) {
            $response['result']['content'][] = [
                'type' => 'text',
                'text' => 'Warning: the Flow Engine source changed on disk after this server started, so this answer may be wrong or outdated. Restart the MCP server and call again.',
            ];
        }

        return $response;
    }

    // -------------------------------------------------------------------------
    // Tool definitions
    // -------------------------------------------------------------------------

    /** @return McpTool[] */
    private function buildTools(): array
    {
        $onProgress = fn(string $phase, int $done, int $total) => $this->reportAnalysisProgress($phase, $done, $total, $this->originalParent);

        $budgeted = new BudgetedTool();

        return array_map(static fn(McpToolUnit $unit): McpTool => $budgeted->decorate($unit->definition()), McpTools::all($onProgress));
    }

    // -------------------------------------------------------------------------
    // Protocol helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed>|object $result
     * @return array<string, mixed>
     */
    private function respond(mixed $id, array|object $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResponse(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => [
                'code'    => $code,
                'message' => $message,
            ],
        ];
    }

    private function writeResponse(array $response): void
    {
        fwrite(STDOUT, json_encode($response) . "\n");
    }
}
