<?php

namespace FlowEngine\Application\MCP;

/** Gives a tool the optional `max_chars` and `offset` arguments and holds its result, errors included, to the budget. */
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
        if ($maxChars === null) {
            if ($offset !== null) {
                throw new \InvalidArgumentException('offset requires max_chars.');
            }

            return $handler($args);
        }
        $this->budget->assertMaxChars($maxChars);
        unset($args['max_chars'], $args['offset']);

        try {
            $text = $handler($args);
        } catch (\Throwable $e) {
            throw $this->withinBudget($e, $maxChars);
        }

        return $this->budget->apply($text, $maxChars, $offset);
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
        $kept = $maxChars - 64;
        $suffix = ' … [error message truncated: ' . ($length - $kept) . ' chars omitted]';

        return new \RuntimeException(mb_substr($message, 0, $kept, 'UTF-8') . $suffix, 0, $error);
    }
}
