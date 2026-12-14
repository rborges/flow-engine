<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\UnresolvedCall;

/**
 * Resolve as chamadas de um corpo TS/JS ao alvo que o analisador consegue provar.
 *
 * - `this.m()` -> método da classe que contém a chamada (aresta resolved);
 * - `this.prop.m()` / `param.m()` / `local.m()` -> método da classe do tipo declarado:
 *   classe do próprio arquivo vira aresta direta; classe importada de outro arquivo da
 *   aplicação vira aresta virtual `ts_import:<módulo>.<Classe>::<método>`, que o
 *   CrossLanguageEdgeDetector troca pelo nó real (ou descarta, se ele não existir);
 * - `fn()` de um import relativo -> aresta virtual `ts_import:<módulo>::<símbolo>`;
 * - `new X()` -> chamada a `X::constructor`: aresta se o construtor é declarado (no arquivo, ou
 *   no módulo importado, via `ts_import:<módulo>.<Classe>::constructor`); senão nada, porque
 *   instanciar classe sem construtor declarado não é chamada perdida;
 * - método que a classe não declara (`this.m()`, receptor tipado por ela) numa classe com `extends`,
 *   `super.m()` e receptor tipado por interface declarada no arquivo -> aresta virtual
 *   `ts_import:<módulo>.<Tipo>::<método>`, que o detector resolve pela hierarquia
 *   (TypeScriptTypeHierarchy: método herdado, ou `via_interface` para cada implementação);
 * - receptor sem tipo conhecido -> UnresolvedCall, nunca aresta.
 *
 * Receptores que não são da aplicação (globais como `console`, tipos primitivos e de
 * biblioteca, imports de pacote npm) não geram nada: não há alvo a resolver nem chamada
 * da aplicação a perder.
 */
final class TypeScriptCallResolver
{
    private const RECEIVER_MAX_LENGTH = 80;

    /** Globais e tipos de runtime/lib: o alvo não é código do projeto. */
    private const EXTERNAL_NAMES = [
        'console', 'JSON', 'Math', 'Object', 'Array', 'Number', 'String', 'Boolean', 'Symbol', 'BigInt',
        'Promise', 'Date', 'RegExp', 'Error', 'Reflect', 'Proxy', 'Intl', 'Map', 'Set', 'WeakMap', 'WeakSet',
        'URL', 'URLSearchParams', 'process', 'window', 'document', 'globalThis', 'global', 'Buffer',
        'localStorage', 'sessionStorage', 'navigator', 'location', 'history', 'performance', 'crypto',
        'Function', 'Record', 'Partial', 'Readonly', 'Required', 'Pick', 'Omit', 'ReadonlyArray',
        'string', 'number', 'boolean', 'bigint', 'symbol', 'void', 'never', 'object', 'null', 'undefined',
    ];

    private const NEW_PATTERN = '/\bnew\s+([A-Za-z_$][\w$]*)(?:\s*\.\s*([A-Za-z_$][\w$]*))?\s*(?:<[^()]*?>\s*)?\(/';

    private const CALL_PATTERN = '/(?<![\w$.\)\]])'
        . '([A-Za-z_$][\w$]*(?:\s*[!?]?\.\s*[A-Za-z_$][\w$]*)*?)'
        . '\s*[!?]?\.\s*([A-Za-z_$][\w$]*)\s*(?:<[^()]*?>\s*)?\(/';

    /**
     * @param array<string, array{module: ?string, exported: string, kind: string}> $bindings imports: nome local => origem
     * @param array<string, array<string, string>> $classMembers classe qualificada => método => id do nó
     * @param array<string, array<string, ?string>> $classPropertyTypes classe qualificada => propriedade => tipo
     * @param array<string, string> $classByShortName nome curto => classe qualificada (só nomes únicos)
     * @param array<string, true> $nonClassTypes interface/type/enum declarados no arquivo
     * @param array<string, array<string, ?string>> $localTypes id do nó => variável/parâmetro => tipo
     * @param array<string, string> $superclasses classe qualificada => chave `<módulo>.<Base>` do `extends` da aplicação
     * @param array<string, string> $interfaces interface declarada no arquivo => chave `<módulo>.<Nome>`
     */
    public function __construct(
        private readonly string $language,
        private readonly string $file,
        private readonly array $bindings,
        private readonly array $classMembers,
        private readonly array $classPropertyTypes,
        private readonly array $classByShortName,
        private readonly array $nonClassTypes,
        private readonly array $localTypes,
        private readonly array $superclasses = [],
        private readonly array $interfaces = []
    ) {
    }

    /**
     * Chamada simples `name(...)` a um símbolo importado de outro arquivo da aplicação.
     */
    public function importedCall(string $name, string $nodeId, int $lineNo): ?Edge
    {
        if (array_key_exists($name, $this->localTypes[$nodeId] ?? [])) {
            return null; // parâmetro ou variável local com o mesmo nome esconde o import
        }

        $binding = $this->bindings[$name] ?? null;
        if ($binding === null || $binding['module'] === null || $binding['kind'] === 'namespace') {
            return null;
        }

        return new Edge($nodeId, 'ts_import:' . $binding['module'] . '::' . $binding['exported'], $name, 'import_call', Edge::RESOLVED, $lineNo);
    }

    /**
     * Instanciações `new X(...)` / `new ns.X(...)` de uma linha (código já mascarado).
     *
     * @return Edge[]
     */
    public function constructorCalls(string $mask, int $lineNo, string $nodeId): array
    {
        if (!preg_match_all(self::NEW_PATTERN, $mask, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $edges = [];
        foreach ($matches as $match) {
            $edge = $this->constructorCall($match[1], ($match[2] ?? '') !== '' ? $match[2] : null, $nodeId, $lineNo);
            if ($edge !== null && $edge->to() !== $nodeId) {
                $edges[] = $edge;
            }
        }

        return $edges;
    }

    private function constructorCall(string $name, ?string $member, string $nodeId, int $lineNo): ?Edge
    {
        if (array_key_exists($name, $this->localTypes[$nodeId] ?? [])) {
            return null; // variável local com o nome da classe: o alvo não é provado
        }

        if ($member === null && isset($this->classByShortName[$name])) {
            $target = $this->classMembers[$this->classByShortName[$name]]['constructor'] ?? null;

            return $target === null ? null : new Edge($nodeId, $target, 'constructor', 'ts_call');
        }

        $binding = $this->bindings[$name] ?? null;
        if ($binding === null || $binding['module'] === null) {
            return null;
        }

        if ($member !== null) {
            if ($binding['kind'] !== 'namespace') {
                return null;
            }
            $class = $member;
        } elseif ($binding['kind'] === 'namespace') {
            return null;
        } else {
            $class = $binding['exported'];
        }

        return new Edge(
            $nodeId,
            'ts_import:' . $binding['module'] . '.' . $class . '::constructor',
            'constructor',
            'import_call',
            Edge::RESOLVED,
            $lineNo
        );
    }

    /**
     * Chamadas `receptor.método(...)` de uma linha (código já mascarado).
     *
     * @return array{edges: Edge[], unresolved: UnresolvedCall[]}
     */
    public function memberCalls(string $mask, int $lineNo, string $nodeId, ?string $classQualified): array
    {
        $result = ['edges' => [], 'unresolved' => []];

        if (!preg_match_all(self::CALL_PATTERN, $mask, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $result;
        }

        foreach ($calls as $call) {
            if (preg_match('/\bnew\s+$/', substr($mask, 0, $call[0][1]))) {
                continue; // `new Foo.Bar()` não é chamada de método
            }

            $chain = preg_split('/\s*[!?]?\.\s*/', trim($call[1][0])) ?: [];
            $method = $call[2][0];

            $outcome = $this->resolve($chain, $method, $nodeId, $classQualified, $lineNo);
            if ($outcome instanceof Edge) {
                if ($outcome->to() !== $nodeId) { // recursão não é aresta, como nas chamadas a funções de topo
                    $result['edges'][] = $outcome;
                }
            } elseif ($outcome === false) {
                $result['unresolved'][] = new UnresolvedCall(
                    $nodeId,
                    $method,
                    $this->file,
                    $lineNo,
                    $this->receiverText($chain),
                    $this->language
                );
            }
        }

        return $result;
    }

    /**
     * @param string[] $chain receptor, sem o método chamado: ['this', 'svc'] em `this.svc.m()`
     * @return Edge|false|null aresta; false = receptor sem tipo (UnresolvedCall); null = fora da aplicação
     */
    private function resolve(array $chain, string $method, string $nodeId, ?string $classQualified, int $lineNo): Edge|false|null
    {
        $head = $chain[0];

        if ($head === 'this') {
            return $this->resolveThis(array_slice($chain, 1), $method, $nodeId, $classQualified, $lineNo);
        }
        if ($head === 'super') {
            $base = $classQualified === null ? null : ($this->superclasses[$classQualified] ?? null);

            return $base !== null && count($chain) === 1 ? $this->hierarchyPlaceholder($base, $method, $nodeId, $lineNo) : false;
        }

        if (array_key_exists($head, $this->localTypes[$nodeId] ?? [])) {
            return count($chain) === 1
                ? $this->resolveTyped($this->localTypes[$nodeId][$head], $method, $nodeId, $lineNo)
                : false;
        }

        $binding = $this->bindings[$head] ?? null;
        if ($binding !== null) {
            return $this->resolveImportedReceiver($binding, array_slice($chain, 1), $method, $nodeId, $lineNo);
        }

        if (in_array($head, self::EXTERNAL_NAMES, true)) {
            return null;
        }

        $sameFileClass = $this->classByShortName[$head] ?? null;
        if ($sameFileClass !== null && count($chain) === 1) {
            return $this->classMethodEdge($sameFileClass, $method, $nodeId) ?? false;
        }

        return false;
    }

    /**
     * @param string[] $path propriedades entre `this` e o método
     */
    private function resolveThis(array $path, string $method, string $nodeId, ?string $classQualified, int $lineNo): Edge|false|null
    {
        if ($classQualified === null) {
            return false;
        }

        if ($path === []) {
            return $this->classMethodEdge($classQualified, $method, $nodeId)
                ?? $this->inheritedMethod($classQualified, $method, $nodeId, $lineNo);
        }

        if (count($path) === 1 && array_key_exists($path[0], $this->classPropertyTypes[$classQualified] ?? [])) {
            return $this->resolveTyped($this->classPropertyTypes[$classQualified][$path[0]], $method, $nodeId, $lineNo);
        }

        return false;
    }

    /**
     * @param array{module: ?string, exported: string, kind: string} $binding
     * @param string[] $path
     */
    private function resolveImportedReceiver(array $binding, array $path, string $method, string $nodeId, int $lineNo): Edge|false|null
    {
        if ($binding['module'] === null) {
            return null; // pacote npm: fora da aplicação
        }
        if ($path !== []) {
            return false;
        }

        if ($binding['kind'] === 'namespace') {
            return new Edge($nodeId, 'ts_import:' . $binding['module'] . '::' . $method, $method, 'import_call', Edge::RESOLVED, $lineNo);
        }

        // Import nomeado/default com inicial maiúscula é classe (chamada estática); minúscula é valor.
        return ctype_upper($binding['exported'][0])
            ? $this->importedClassMethod($binding, $method, $nodeId, $lineNo)
            : false;
    }

    private function resolveTyped(?string $type, string $method, string $nodeId, int $lineNo): Edge|false|null
    {
        if ($type === null || $type === 'any' || $type === 'unknown') {
            return false;
        }

        $binding = $this->bindings[$type] ?? null;
        if ($binding !== null) {
            return $binding['module'] === null || $binding['kind'] === 'namespace'
                ? null
                : $this->importedClassMethod($binding, $method, $nodeId, $lineNo);
        }

        $sameFileClass = $this->classByShortName[$type] ?? null;
        if ($sameFileClass !== null) {
            return $this->classMethodEdge($sameFileClass, $method, $nodeId)
                ?? $this->inheritedMethod($sameFileClass, $method, $nodeId, $lineNo);
        }

        if (isset($this->interfaces[$type])) {
            return $this->hierarchyPlaceholder($this->interfaces[$type], $method, $nodeId, $lineNo);
        }

        if (isset($this->nonClassTypes[$type])) {
            return false; // interface/type do arquivo: o despacho real não é estático
        }

        return null; // primitivo, tipo de lib ou global: fora da aplicação
    }

    /**
     * @param array{module: ?string, exported: string, kind: string} $binding
     */
    private function importedClassMethod(array $binding, string $method, string $nodeId, int $lineNo): Edge
    {
        return new Edge(
            $nodeId,
            'ts_import:' . $binding['module'] . '.' . $binding['exported'] . '::' . $method,
            $method,
            'import_call',
            Edge::RESOLVED,
            $lineNo
        );
    }

    /**
     * Método que a classe não declara: placeholder para o detector subir o `extends` quando a classe
     * herda de outra da aplicação; sem base conhecida, receptor sem alvo (UnresolvedCall).
     */
    private function inheritedMethod(string $classQualified, string $method, string $nodeId, int $lineNo): Edge|false
    {
        return isset($this->superclasses[$classQualified])
            ? $this->hierarchyPlaceholder($classQualified, $method, $nodeId, $lineNo)
            : false;
    }

    private function hierarchyPlaceholder(string $typeKey, string $method, string $nodeId, int $lineNo): Edge
    {
        return new Edge($nodeId, 'ts_import:' . $typeKey . '::' . $method, $method, 'import_call', Edge::RESOLVED, $lineNo);
    }

    private function classMethodEdge(string $classQualified, string $method, string $nodeId): ?Edge
    {
        $target = $this->classMembers[$classQualified][$method] ?? null;

        return $target === null ? null : new Edge($nodeId, $target, $method, 'ts_call');
    }

    /**
     * @param string[] $chain
     */
    private function receiverText(array $chain): string
    {
        $text = implode('.', $chain);

        return strlen($text) > self::RECEIVER_MAX_LENGTH
            ? substr($text, 0, self::RECEIVER_MAX_LENGTH - 3) . '...'
            : $text;
    }
}
