<?php

namespace FlowEngine\Application\AppMap;

use FlowEngine\Domain\Contracts\Flow;

/**
 * Nós de um serviço por arquivo, para achar o id do handler de uma rota pela classe e pelo membro.
 */
final class HandlerNodeIndex
{
    /** @var array<string, array<int, array{class: string, method: string, id: string}>> */
    private array $byFile = [];

    public function __construct(Flow $flow, private readonly string $root)
    {
        foreach ($flow->nodes() as $node) {
            $this->byFile[self::normalize($node->file())][] = ['class' => $node->class(), 'method' => $node->method(), 'id' => $node->id()];
        }
    }

    public function find(string $file, string $class, string $method): ?string
    {
        foreach ($this->byFile[self::normalize($file)] ?? [] as $node) {
            if ($node['class'] === $class && $node['method'] === $method) {
                return $node['id'];
            }
        }

        return null;
    }

    /**
     * @return array<string, string> membro => id
     */
    public function members(string $file, string $class): array
    {
        $members = [];
        foreach ($this->byFile[self::normalize($file)] ?? [] as $node) {
            if ($node['class'] === $class) {
                $members[$node['method']] ??= $node['id'];
            }
        }

        return $members;
    }

    /**
     * @return string[] ids dos nós do arquivo com esse membro
     */
    public function named(string $file, string $method): array
    {
        $ids = [];
        foreach ($this->byFile[self::normalize($file)] ?? [] as $node) {
            if ($node['method'] === $method) {
                $ids[] = $node['id'];
            }
        }

        return $ids;
    }

    /**
     * Caminho relativo à raiz, com `/`, como os parsers usam para montar o módulo.
     */
    public function relative(string $file): string
    {
        $root = rtrim(self::normalize($this->root), '/');
        $file = self::normalize($file);

        return str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : ltrim($file, '/');
    }

    public static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return preg_match('/^[A-Za-z]:\//', $path) === 1 ? lcfirst($path) : $path;
    }
}
