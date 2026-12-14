<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use FlowEngine\Domain\Flow\SymbolDTO;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Domain\Flow\NodeFactory;
use FlowEngine\Domain\Flow\ProjectRelativePath;
use FlowEngine\Domain\Flow\UnresolvedCall;

/**
 * Contexto compartilhado entre todos os visitors.
 * 
 * Armazena:
 * - Estado atual da análise (namespace, classe, método)
 * - Nodes e edges coletados
 * - Informações auxiliares (traits usados, etc.)
 * 
 * IMPORTANTE:
 * - Modificado in-place por visitors
 * - Um contexto por arquivo analisado
 * - Reset entre arquivos
 * 
 * @internal
 */
final class VisitorContext
{
    /** @var Node[] Nodes coletados */
    private array $nodes = [];

    /** @var Edge[] Edges coletadas */
    private array $edges = [];

    /** @var UnresolvedCall[] Chamadas cujo receptor não foi tipado */
    private array $unresolvedCalls = [];

    /** @var SymbolDTO[] Top-level symbols (imports, exports, functions, consts) */
    private array $symbols = [];

    /** Namespace atual sendo processado */
    private ?string $currentNamespace = null;

    /** @var string[] Pilha de classes (suporta classes aninhadas/anônimas) */
    private array $classStack = [];

    /** Método atual sendo processado */
    private ?string $currentMethod = null;

    /** Função livre atual (declarada fora de classe), se houver */
    private ?string $currentFunction = null;

    /** @var string[] Traits usados pela classe atual */
    private array $currentTraits = [];

    /** @var string[] PHP 8 attribute names on the current class */
    private array $currentClassAttributes = [];

    /** @var array<string, string> alias => FQN from `use` statements */
    private array $useMap = [];

    /** FQN of parent class currently being extended (null if no extends) */
    private ?string $currentParent = null;

    /** True when the current class-like context is an interface declaration */
    private bool $currentClassIsInterface = false;

    private bool $currentClassIsTrait = false;

    /** HTTP base path from class-level #[Route('/prefix')] (null = no class route) */
    private ?string $classHttpBasePath = null;

    /**
     * Maps property name → type of `$this->prop`. Seeded by ClassVisitor from the typed
     * property declarations (including constructor-promoted ones), then refined in
     * traversal order by assignments (`$this->b = $this->a`, `$this->x = $typedParam`)
     * and framework conventions (CodeIgniter `$this->load->library()`).
     * Reset on each class-like.
     *
     * Used by MethodCallVisitor to resolve $this->prop->method() to the correct class.
     *
     * @var array<string, TypeBinding>
     */
    private array $propertyTypes = [];

    /**
     * Metodos da classe atual que devolvem a propria instancia
     * (`return $this` ou tipo de retorno self/static), chaveados em minusculas.
     *
     * @var array<string, true>
     */
    private array $selfReturningMethods = [];

    /**
     * Maps local variable name → type within the current method or function.
     * Seeded with the typed parameters on entry, then updated by LocalAssignVisitor
     * ($var = new Foo(), $var = $typed, reassignment drops the type).
     * Reset on each method/function entry and exit (setMethod, setFunction).
     *
     * Used by MethodCallVisitor to resolve $var->method() to the correct class.
     *
     * @var array<string, TypeBinding>
     */
    private array $localVariableTypes = [];

    /**
     * Locals of the enclosing scopes while inside a closure or arrow function.
     *
     * @var array<int, array<string, TypeBinding>>
     */
    private array $scopeStack = [];

    /**
     * State of the enclosing class-like (and method/function) saved when a class-like is
     * entered inside another one: an anonymous class in a method must not erase what the
     * method and the outer class know.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $classStateStack = [];

    /**
     * @param string|null $fileNodeId ID do nó-arquivo deste arquivo (null quando o
     *                                arquivo não tem código executável de topo).
     */
    public function __construct(
        private readonly string $file,
        private readonly NodeFactory $nodeFactory,
        private readonly ?string $fileNodeId = null,
        private readonly ?string $projectRoot = null
    ) {}

    /**
     * Raiz do projeto — usada para resolver includes e manter IDs relativos.
     *
     * @internal
     */
    public function projectRoot(): ?string
    {
        return $this->projectRoot;
    }

    /**
     * Caminho do arquivo atual relativo à raiz do projeto.
     *
     * @internal
     */
    public function relativeFile(): string
    {
        return ProjectRelativePath::for($this->file, $this->projectRoot);
    }

    /**
     * ID do nó-arquivo, ou null se este arquivo não é um script.
     *
     * @internal
     */
    public function fileNodeId(): ?string
    {
        return $this->fileNodeId;
    }

    // ==========================================
    // Getters de Estado
    // ==========================================

    /**
     * @internal
     */
    public function file(): string
    {
        return $this->file;
    }

    /**
     * @internal
     */
    public function currentNamespace(): ?string
    {
        return $this->currentNamespace;
    }

    /**
     * Retorna classe atual (null se fora de classe ou em classe anônima).
     *
     * @internal
     */
    public function currentClass(): ?string
    {
        $current = end($this->classStack);
        // Retorna null se stack vazia (false) ou classe anônima ('')
        return ($current !== false && $current !== '') ? $current : null;
    }

    /**
     * @internal
     */
    public function currentMethod(): ?string
    {
        return $this->currentMethod;
    }

    /**
     * @internal
     * @return string[]
     */
    public function currentTraits(): array
    {
        return $this->currentTraits;
    }

    /**
     * ID do nó que "contém" o ponto atual da AST — a origem de qualquer aresta.
     *
     * Escopo de método   → Class::method
     * Escopo de função   → func:Namespace\nome
     * Escopo de arquivo  → file:caminho/relativo.php (o nó-arquivo)
     *
     * Retorna null dentro do corpo de uma classe mas fora de um método
     * (defaults de propriedade, constantes de classe): nesse caso não há
     * origem de chamada, e nenhuma aresta deve ser emitida.
     *
     * @internal
     */
    public function currentNodeId(): ?string
    {
        // Qualquer corpo de classe — inclusive anônima, onde currentClass() é null —
        // mantém o comportamento histórico: só há origem dentro de um método nomeado.
        if ($this->classStack !== []) {
            if (!$this->isInsideClass() || $this->currentMethod === null) {
                return null;
            }

            return $this->currentClass() . '::' . $this->currentMethod;
        }

        if ($this->currentFunction !== null) {
            return 'func:' . ($this->currentNamespace !== null
                ? $this->currentNamespace . '\\' . $this->currentFunction
                : $this->currentFunction);
        }

        return $this->fileNodeId;
    }

    /**
     * @internal
     */
    public function currentFunction(): ?string
    {
        return $this->currentFunction;
    }

    /**
     * Entra (nome) ou sai (null) de uma função livre.
     *
     * @internal
     */
    public function setFunction(?string $function): void
    {
        $this->currentFunction = $function;
        // Escopo local próprio, como em setMethod().
        $this->localVariableTypes = [];
    }

    /**
     * @internal
     */
    public function nodeFactory(): NodeFactory
    {
        return $this->nodeFactory;
    }

    // ==========================================
    // Setters de Estado
    // ==========================================

    /**
     * @internal
     */
    public function setNamespace(?string $namespace): void
    {
        $this->currentNamespace = $namespace;
    }

    /**
     * Push classe na pilha (enter) ou pop (leave).
     *
     * @internal
     * @param string|null $class Nome da classe (null para pop)
     */
    public function setClass(?string $class): void
    {
        if ($class !== null) {
            // Push: entrando numa classe. Guarda o estado de quem a contém (método, tipos de
            // propriedade, traits...) para devolvê-lo ao sair: uma classe anônima dentro de
            // um método não pode apagar o que o método e a classe externa já sabem.
            $this->classStateStack[] = $this->snapshotClassState();
            $this->classStack[] = $class;
            $this->resetClassState();

            return;
        }

        // Pop: saindo de uma classe
        array_pop($this->classStack);
        $enclosing = array_pop($this->classStateStack);
        if ($enclosing === null) {
            $this->resetClassState();

            return;
        }
        $this->restoreClassState($enclosing);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotClassState(): array
    {
        return [
            'traits' => $this->currentTraits,
            'attributes' => $this->currentClassAttributes,
            'isInterface' => $this->currentClassIsInterface,
            'isTrait' => $this->currentClassIsTrait,
            'httpBasePath' => $this->classHttpBasePath,
            'propertyTypes' => $this->propertyTypes,
            'selfReturning' => $this->selfReturningMethods,
            'parent' => $this->currentParent,
            'method' => $this->currentMethod,
            'locals' => $this->localVariableTypes,
            'scopes' => $this->scopeStack,
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function restoreClassState(array $state): void
    {
        $this->currentTraits = $state['traits'];
        $this->currentClassAttributes = $state['attributes'];
        $this->currentClassIsInterface = $state['isInterface'];
        $this->currentClassIsTrait = $state['isTrait'];
        $this->classHttpBasePath = $state['httpBasePath'];
        $this->propertyTypes = $state['propertyTypes'];
        $this->selfReturningMethods = $state['selfReturning'];
        $this->currentParent = $state['parent'];
        $this->currentMethod = $state['method'];
        $this->localVariableTypes = $state['locals'];
        $this->scopeStack = $state['scopes'];
    }

    private function resetClassState(): void
    {
        // Limpar traits, atributos, flag de interface, route base e property types quando muda de classe
        $this->currentTraits = [];
        $this->currentClassAttributes = [];
        $this->currentClassIsInterface = false;
        $this->currentClassIsTrait = false;
        $this->classHttpBasePath = null;
        $this->propertyTypes = [];
        $this->selfReturningMethods = [];
        $this->currentParent = null;
        $this->scopeStack = [];
    }

    /**
     * @internal
     * @param string[] $methods nomes de metodos que devolvem a propria instancia
     */
    public function setSelfReturningMethods(array $methods): void
    {
        $this->selfReturningMethods = [];
        foreach ($methods as $method) {
            $this->selfReturningMethods[strtolower($method)] = true;
        }
    }

    /**
     * True quando o metodo da classe atual declara devolver a propria instancia.
     *
     * @internal
     */
    public function isSelfReturningMethod(string $method): bool
    {
        return isset($this->selfReturningMethods[strtolower($method)]);
    }

    /**
     * @internal
     */
    public function setMethod(?string $method): void
    {
        $this->currentMethod = $method;
        // Reset local variable types on each method entry/exit
        $this->localVariableTypes = [];
    }

    /**
     * @internal
     */
    public function addTrait(string $trait): void
    {
        $this->currentTraits[] = $trait;
    }

    /**
     * Armazena os nomes de atributos PHP 8 da classe atual.
     *
     * @internal
     * @param string[] $attributes
     */
    public function setClassAttributes(array $attributes): void
    {
        $this->currentClassAttributes = $attributes;
    }

    /**
     * Retorna os nomes de atributos PHP 8 da classe atual.
     *
     * @internal
     * @return string[]
     */
    public function getClassAttributes(): array
    {
        return $this->currentClassAttributes;
    }

    /**
     * Store the HTTP base path extracted from a class-level #[Route('/prefix')] attribute.
     *
     * @internal
     */
    public function setClassHttpBasePath(?string $basePath): void
    {
        $this->classHttpBasePath = $basePath;
    }

    /**
     * Returns the HTTP base path for the current class, or null if none was found.
     *
     * @internal
     */
    public function classHttpBasePath(): ?string
    {
        return $this->classHttpBasePath;
    }

    // ==========================================
    // Use-Statement / Import Tracking
    // ==========================================

    /**
     * Register a `use` alias → FQN mapping for the current file.
     *
     * @internal
     */
    public function addUse(string $alias, string $fqn): void
    {
        $this->useMap[$alias] = $fqn;
    }

    /**
     * Resolve a class name through the use-statement map, then fall back to namespace FQN.
     *
     * @internal
     */
    public function resolveClass(string $name): string
    {
        // Already globally qualified
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        // Single-segment: look up exact alias
        if (!str_contains($name, '\\')) {
            if (isset($this->useMap[$name])) {
                return $this->useMap[$name];
            }
        } else {
            // Multi-segment: check if the leading segment is an alias
            $parts     = explode('\\', $name, 2);
            $firstPart = $parts[0];
            if (isset($this->useMap[$firstPart])) {
                return $this->useMap[$firstPart] . '\\' . $parts[1];
            }
        }

        return $this->resolveFQN($name);
    }

    // ==========================================
    // Interface Tracking
    // ==========================================

    /**
     * @internal
     */
    public function setClassIsInterface(bool $isInterface): void
    {
        $this->currentClassIsInterface = $isInterface;
    }

    /**
     * True when parsing an interface declaration (not a concrete class).
     *
     * @internal
     */
    public function currentClassIsInterface(): bool
    {
        return $this->currentClassIsInterface;
    }

    /**
     * @internal
     */
    public function setClassIsTrait(bool $isTrait): void
    {
        $this->currentClassIsTrait = $isTrait;
    }

    /**
     * True when parsing a trait declaration.
     *
     * @internal
     */
    public function currentClassIsTrait(): bool
    {
        return $this->currentClassIsTrait;
    }

    // ==========================================
    // Property Type Tracking
    // ==========================================

    /**
     * Register a property → FQN binding for $this->prop dispatch resolution.
     *
     * @internal
     */
    public function setPropertyType(string $propName, string $fqn): void
    {
        $this->propertyTypes[$propName] = TypeBinding::resolved($fqn);
    }

    /**
     * @internal
     */
    public function setPropertyBinding(string $propName, TypeBinding $binding): void
    {
        $this->propertyTypes[$propName] = $binding;
    }

    /**
     * Returns the FQN of a property only when its type is one proven class, or null
     * (untracked, union or `inferred` by convention). Callers that accept candidates
     * (and emit `inferred` edges for them) use getPropertyBinding().
     *
     * @internal
     */
    public function getPropertyType(string $propName): ?string
    {
        return ($this->propertyTypes[$propName] ?? null)?->resolvedClass();
    }

    /**
     * @internal
     */
    public function getPropertyBinding(string $propName): ?TypeBinding
    {
        return $this->propertyTypes[$propName] ?? null;
    }

    /**
     * Register a local variable → FQN binding within the current method.
     *
     * Called when $var = new Foo() is seen inside a method body.
     *
     * @internal
     */
    public function setLocalVariableType(string $varName, string $fqn): void
    {
        $this->localVariableTypes[$varName] = TypeBinding::resolved($fqn);
    }

    /**
     * @internal
     */
    public function setLocalVariableBinding(string $varName, TypeBinding $binding): void
    {
        $this->localVariableTypes[$varName] = $binding;
    }

    /**
     * The variable was reassigned to something untyped: forget what it was.
     *
     * @internal
     */
    public function forgetLocalVariableType(string $varName): void
    {
        unset($this->localVariableTypes[$varName]);
    }

    /**
     * Returns the FQN of a local variable only when its type is one proven class, or null
     * (untracked, union or `inferred`). Callers that accept candidates use
     * getLocalVariableBinding().
     *
     * @internal
     */
    public function getLocalVariableType(string $varName): ?string
    {
        return ($this->localVariableTypes[$varName] ?? null)?->resolvedClass();
    }

    /**
     * Enters a closure: only the variables imported with `use` survive from the outer scope;
     * everything else is invisible inside it. Pair with leaveFunctionScope().
     *
     * @internal
     * @param string[] $importedVariables names (without `$`) of the closure's `use` variables
     */
    public function enterClosureScope(array $importedVariables): void
    {
        $outer = $this->localVariableTypes;
        $this->scopeStack[] = $outer;

        $this->localVariableTypes = [];
        foreach ($importedVariables as $name) {
            if (isset($outer[$name])) {
                $this->localVariableTypes[$name] = $outer[$name];
            }
        }
    }

    /**
     * Enters an arrow function: it sees every outer variable (captured by value). Its
     * parameters, bound right after, shadow them. Pair with leaveFunctionScope().
     *
     * @internal
     */
    public function enterArrowFunctionScope(): void
    {
        $this->scopeStack[] = $this->localVariableTypes;
    }

    /**
     * Leaves a closure or arrow function and restores the outer variables. The variables the
     * closure imported by reference can have been rebound inside it: those the outer scope
     * can no longer vouch for are dropped.
     *
     * @internal
     * @param string[] $byReferenceVariables names of the `use (&$x)` variables
     */
    public function leaveFunctionScope(array $byReferenceVariables = []): void
    {
        $inner = $this->localVariableTypes;
        $outer = array_pop($this->scopeStack) ?? [];

        foreach ($byReferenceVariables as $name) {
            if (($inner[$name] ?? null) !== ($outer[$name] ?? null)) {
                unset($outer[$name]);
            }
        }

        $this->localVariableTypes = $outer;
    }

    /**
     * @internal
     */
    public function getLocalVariableBinding(string $varName): ?TypeBinding
    {
        return $this->localVariableTypes[$varName] ?? null;
    }

    // ==========================================
    // Inheritance Tracking
    // ==========================================

    /**
     * @internal
     */
    public function setCurrentParent(?string $fqn): void
    {
        $this->currentParent = $fqn;
    }

    /**
     * @internal
     */
    public function currentParent(): ?string
    {
        return $this->currentParent;
    }

    // ==========================================
    // Collectors (Nodes & Edges)
    // ==========================================

    /**
     * Adiciona node coletado.
     * 
     * @internal
     */
    public function addNode(Node $node): void
    {
        $this->nodes[] = $node;
    }

    /**
     * Adiciona edge coletada.
     * 
     * @internal
     */
    public function addEdge(Edge $edge): void
    {
        $this->edges[] = $edge;
    }

    /**
     * Retorna todos os nodes coletados.
     * 
     * @internal
     * @return Node[]
     */
    public function getNodes(): array
    {
        return $this->nodes;
    }

    /**
     * Retorna todas as edges coletadas.
     *
     * @internal
     * @return Edge[]
     */
    public function getEdges(): array
    {
        return $this->edges;
    }

    /**
     * Registra uma chamada de método cujo receptor não pôde ser tipado.
     *
     * @internal
     */
    public function addUnresolvedCall(UnresolvedCall $call): void
    {
        $this->unresolvedCalls[] = $call;
    }

    /**
     * @internal
     * @return UnresolvedCall[]
     */
    public function getUnresolvedCalls(): array
    {
        return $this->unresolvedCalls;
    }

    /**
     * Adiciona um symbol coletado.
     *
     * @internal
     */
    public function addSymbol(SymbolDTO $symbol): void
    {
        $this->symbols[] = $symbol;
    }

    /**
     * Retorna todos os symbols coletados.
     *
     * @internal
     * @return SymbolDTO[]
     */
    public function getSymbols(): array
    {
        return $this->symbols;
    }

    // ==========================================
    // Utilities
    // ==========================================

    /**
     * Resolve FQN (Fully Qualified Name) de uma classe.
     * 
     * Se a classe não tem namespace, adiciona o namespace atual.
     * 
     * @internal
     * @param string $className Nome da classe (pode ser FQN ou relativo)
     * @return string FQN da classe
     */
    public function resolveFQN(string $className): string
    {
        // Já é FQN (tem backslash)
        if (str_contains($className, '\\')) {
            return $className;
        }

        // Adicionar namespace atual
        if ($this->currentNamespace) {
            return $this->currentNamespace . '\\' . $className;
        }

        // Sem namespace (global)
        return $className;
    }

    /**
     * Verifica se estamos dentro de um método.
     *
     * @internal
     */
    public function isInsideMethod(): bool
    {
        return $this->isInsideClass() && $this->currentMethod !== null;
    }

    /**
     * Verifica se estamos dentro de uma classe nomeada (não anônima).
     *
     * @internal
     */
    public function isInsideClass(): bool
    {
        $current = end($this->classStack);
        return $current !== false && $current !== '';
    }
}