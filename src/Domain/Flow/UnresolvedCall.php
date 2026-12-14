<?php

declare(strict_types=1);

namespace FlowEngine\Domain\Flow;

/**
 * Chamada de método cujo receptor o analisador não conseguiu tipar.
 *
 * Não é aresta: não tem destino, não entra em ciclos, caminhos nem fan-out.
 * Existe para que quem consulta "quem chama C::m?" saiba que há chamadas a um
 * método de nome `m` que podem ser dele — em vez de concluir que não há nenhuma.
 *
 * `method` nulo indica nome dinâmico (`$obj->$name()`): não casa com nenhum alvo.
 *
 * Imutável. Value Object.
 */
final readonly class UnresolvedCall
{
    public function __construct(
        public string $fromNodeId,
        public ?string $method,
        public string $file,
        public ?int $line,
        public string $receiver,
        public string $language
    ) {
    }

    public function withFromNodeId(string $fromNodeId): self
    {
        return new self($fromNodeId, $this->method, $this->file, $this->line, $this->receiver, $this->language);
    }

    /**
     * @return array{fromNodeId: string, method: ?string, file: string, line: ?int, receiver: string, language: string}
     */
    public function toArray(): array
    {
        return [
            'fromNodeId' => $this->fromNodeId,
            'method'     => $this->method,
            'file'       => $this->file,
            'line'       => $this->line,
            'receiver'   => $this->receiver,
            'language'   => $this->language,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['fromNodeId'] ?? ''),
            isset($data['method']) ? (string) $data['method'] : null,
            (string) ($data['file'] ?? ''),
            isset($data['line']) ? (int) $data['line'] : null,
            (string) ($data['receiver'] ?? ''),
            (string) ($data['language'] ?? 'php')
        );
    }

    /**
     * Valida a forma de um array serializado.
     *
     * @param mixed $data
     */
    public static function isValidArray(mixed $data): bool
    {
        return is_array($data)
            && is_string($data['fromNodeId'] ?? null)
            && array_key_exists('method', $data)
            && ($data['method'] === null || is_string($data['method']))
            && is_string($data['file'] ?? null)
            && array_key_exists('line', $data)
            && ($data['line'] === null || is_int($data['line']))
            && is_string($data['receiver'] ?? null)
            && is_string($data['language'] ?? null);
    }
}
