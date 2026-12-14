<?php

namespace FlowEngine\Application\MCP;

/** Gives a tool the optional `max_chars`, `offset` and `expect_hash` arguments and holds its result, errors included, to the budget. */
final class BudgetedTool
{
    public function __construct(private ResponseBudget $budget = new ResponseBudget()) {}

    public function decorate(McpTool $tool): McpTool
    {
        $schema = $tool->inputSchema;
        $schema['properties']['max_chars'] = [
            'type' => 'integer',
            'description' => 'Optional response budget in characters (minimum ' . ResponseBudget::MIN_MAX_CHARS . '). '
                . 'A longer result comes back as a JSON envelope (`truncated: true`) with a digest and a `continuation`; '
                . 'pass `continuation.arguments` back with the same call to read the full result in windows.',
        ];
        $schema['properties']['offset'] = [
            'type' => 'integer',
            'description' => 'Optional character offset into the full result, used with max_chars (from `continuation.arguments`).',
        ];
        $schema['properties']['expect_hash'] = [
            'type' => 'string',
            'description' => 'Optional `originalHash` the window must come from, used with offset (from `continuation.arguments`). '
                . 'If the result changed since, the call fails asking to restart from offset 0.',
        ];
        $handler = $tool->handler;

        return new McpTool(
            name: $tool->name,
            description: $tool->description,
            inputSchema: $schema,
            handler: fn(array $args): string => $this->handle($handler, $args),
            annotations: $tool->annotations,
        );
    }

    /**
     * @param callable(array<string, mixed>): string $handler
     * @param array<string, mixed> $args
     */
    private function handle(callable $handler, array $args): string
    {
        $maxChars = $this->integerArgument($args, 'max_chars');
        $offset = $this->integerArgument($args, 'offset');
        $expectHash = isset($args['expect_hash']) ? (string) $args['expect_hash'] : null;
        if ($expectHash !== null && ($maxChars === null || $offset === null)) {
            throw new \InvalidArgumentException('expect_hash requires max_chars and offset.');
        }
        if ($maxChars === null) {
            if ($offset !== null) {
                throw new \InvalidArgumentException('offset requires max_chars.');
            }

            return $handler($args);
        }
        $this->budget->assertMaxChars($maxChars);
        unset($args['max_chars'], $args['offset'], $args['expect_hash']);

        try {
            $text = $handler($args);
        } catch (\Throwable $e) {
            throw $this->withinBudget($e, $maxChars);
        }

        return $this->budget->apply($text, $maxChars, $offset, $expectHash);
    }

    /** @param array<string, mixed> $args */
    private function integerArgument(array $args, string $name): ?int
    {
        $value = $args[$name] ?? null;
        if ($value === null) {
            return null;
        }
        if ((is_int($value) && $value >= 0) || (is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            return (int) $value;
        }

        throw new \InvalidArgumentException("{$name} must be a non-negative integer.");
    }

    private function withinBudget(\Throwable $error, int $maxChars): \Throwable
    {
        $message = $error->getMessage();
        $length = mb_strlen($message, 'UTF-8');
        if ($length <= $maxChars) {
            return $error;
        }
        $json = $this->jsonWithinBudget($message, $maxChars);
        if ($json !== null) {
            return new \RuntimeException($json, 0, $error);
        }
        $kept = $maxChars - 64;
        $suffix = ' … [error message truncated: ' . ($length - $kept) . ' chars omitted]';

        return new \RuntimeException(mb_substr($message, 0, $kept, 'UTF-8') . $suffix, 0, $error);
    }

    /**
     * A JSON error object stays JSON: its lists lose items from the end (`<key>Omitted: n`), then its strings
     * are shortened, until it fits; past that, only its kind and size. Null when the message is not a JSON object.
     */
    private function jsonWithinBudget(string $message, int $maxChars): ?string
    {
        $decoded = json_decode($message, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return null;
        }
        $lists = array_keys(array_filter($decoded, static fn(mixed $value): bool => is_array($value) && array_is_list($value)));
        $longest = max(array_map(static fn(mixed $value): int => is_array($value) ? count($value) : 0, $decoded + [0]));
        for ($keep = $longest; $keep >= 0; $keep--) {
            foreach ([null, 200, 80, 30] as $stringLimit) {
                $fitted = $this->encodeIfFits($this->shrunkError($decoded, $lists, $keep, $stringLimit), $maxChars);
                if ($fitted !== null) {
                    return $fitted;
                }
            }
        }

        $kind = is_string($decoded['kind'] ?? null) ? mb_substr($decoded['kind'], 0, 100, 'UTF-8') : null;

        return $this->encodeIfFits(
            array_filter(['kind' => $kind, 'errorTruncated' => true, 'originalChars' => mb_strlen($message, 'UTF-8')]),
            $maxChars
        );
    }

    /**
     * @param array<string, mixed> $error
     * @param list<string> $lists
     * @return array<string, mixed>
     */
    private function shrunkError(array $error, array $lists, int $keep, ?int $stringLimit): array
    {
        $out = [];
        foreach ($error as $key => $value) {
            if (in_array($key, $lists, true) && count($value) > $keep) {
                $out[$key] = array_slice($value, 0, $keep);
                $out[$key . 'Omitted'] = count($value) - $keep;
                continue;
            }
            if ($stringLimit !== null && is_string($value) && mb_strlen($value, 'UTF-8') > $stringLimit) {
                $value = mb_substr($value, 0, $stringLimit, 'UTF-8') . '…';
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /** @param array<string, mixed> $value */
    private function encodeIfFits(array $value, int $maxChars): ?string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return is_string($encoded) && mb_strlen($encoded, 'UTF-8') <= $maxChars ? $encoded : null;
    }
}
