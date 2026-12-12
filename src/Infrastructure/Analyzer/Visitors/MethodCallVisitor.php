<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\UnresolvedCall;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard as PrettyPrinter;

/**
 * Detecta chamadas de métodos: $obj->method()
 * 
 * Exemplos:
 * - $this->helper()
 * - $user->getName()
 * - (new Service())->process()
 * - $this->repository->find()
 * 
 * Formato da edge:
 * - From: CurrentClass::currentMethod
 * - To: CalledClass::calledMethod
 * - Type: method_call
 * 
 * Quando o receptor não pode ser tipado ($var->method() sem tipo conhecido,
 * $this->prop sem tipo declarado) ou o nome é dinâmico ($obj->$method()), não
 * há aresta: a chamada é registrada como UnresolvedCall.
 *
 * Receptor tipado por: new, $this, parâmetro tipado (qualquer método/função),
 * propriedade tipada, atribuição de um desses e convenção CodeIgniter.
 * Tipo union/intersection ou convenção geram uma aresta `inferred` por classe.
 * 
 * Limitações:
 * - Não resolve tipo de variáveis sem tipo declarado ($var = $factory->make())
 * - Requer análise estática simples (new, $this, encadeamento)
 * 
 * @internal
 */
final class MethodCallVisitor implements NodeVisitor
{
    private const RECEIVER_MAX_LENGTH = 80;

    private ?PrettyPrinter $printer = null;

    /**
     * @internal
     */
    public function supports(Node $node): bool
    {
        return $node instanceof Node\Expr\MethodCall;
    }

    /**
     * @internal
     */
    public function enter(Node $node, VisitorContext $context): void
    {
        /** @var Node\Expr\MethodCall $node */
        
        if ($context->currentNodeId() === null) {
            return;
        }

        // Extrair nome do método chamado
        if (!$node->name instanceof Node\Identifier) {
            // Método dinâmico ($obj->$method()): não casa com nenhum alvo.
            $this->recordUnresolved($node, null, $context);
            return;
        }

        $calledMethod = $node->name->toString();

        // $this->load->library('x') é carga de convenção do CodeIgniter, tratada por
        // CodeIgniterLoaderVisitor: não é chamada de método de projeto a resolver.
        if (CodeIgniterLoaderVisitor::isLoaderCall($node)) {
            return;
        }

        // Tentar inferir a(s) classe(s) sendo chamada(s)
        $binding = $this->inferBinding($node->var, $context, $calledMethod);

        if ($binding === null) {
            $this->recordUnresolved($node, $calledMethod, $context);
            return;
        }

        // Criar edge(s): uma por classe candidata
        $fromId = $context->currentNodeId();
        $confidence = $binding->inferred ? Edge::INFERRED : Edge::RESOLVED;

        foreach ($binding->classes as $calledClass) {
            $context->addEdge(new Edge(
                $fromId,
                $calledClass . '::' . $calledMethod,
                $calledMethod,
                'method_call',
                $confidence
            ));
        }
    }

    /**
     * Tipo(s) do receptor: variável local/parâmetro e $this->prop podem ter mais de uma
     * classe candidata; o resto vem de inferClass() (uma classe, resolved).
     */
    private function inferBinding(Node\Expr $expr, VisitorContext $context, string $targetMethod): ?TypeBinding
    {
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name) && $expr->name !== 'this') {
            return $context->getLocalVariableBinding($expr->name);
        }

        if (
            $expr instanceof Node\Expr\PropertyFetch &&
            $expr->var instanceof Node\Expr\Variable &&
            $expr->var->name === 'this' &&
            $expr->name instanceof Node\Identifier
        ) {
            return $context->getPropertyBinding($expr->name->toString());
        }

        $class = $this->inferClass($expr, $context, $targetMethod);

        return $class !== null ? TypeBinding::resolved($class) : null;
    }

    private function recordUnresolved(Node\Expr\MethodCall $node, ?string $method, VisitorContext $context): void
    {
        $context->addUnresolvedCall(new UnresolvedCall(
            fromNodeId: $context->currentNodeId(),
            method: $method,
            file: $context->file(),
            line: $node->getStartLine() > 0 ? $node->getStartLine() : null,
            receiver: $this->receiverText($node->var),
            language: 'php'
        ));
    }

    /**
     * Texto curto do receptor ($m, $this->mailer), truncado.
     */
    private function receiverText(Node\Expr $receiver): string
    {
        $this->printer ??= new PrettyPrinter();
        $text = preg_replace('/\s+/', ' ', $this->printer->prettyPrintExpr($receiver)) ?? '';

        return mb_strlen($text) > self::RECEIVER_MAX_LENGTH
            ? mb_substr($text, 0, self::RECEIVER_MAX_LENGTH - 3) . '...'
            : $text;
    }

    /**
     * @internal
     */
    public function leave(Node $node, VisitorContext $context): void
    {
        // Nada a fazer
    }

    /**
     * Tenta inferir a classe de uma variável/expressão.
     * 
     * Casos suportados:
     * - $this->method() → classe atual
     * - new Class() → Class
     * - self/static → classe atual
     * - Encadeamento: $obj->foo()->bar() (só com retorno fluente conhecido)
     * - Property: $this->property->method()
     * 
     * - Variável com tipo conhecido (parâmetro tipado, $var = new Foo()), quando uma só classe
     * 
     * @internal
     */
    private function inferClass(Node\Expr $expr, VisitorContext $context, ?string $targetMethod = null): ?string
    {
        // Caso 1: $this->method()
        if ($expr instanceof Node\Expr\Variable && $expr->name === 'this') {
            return $context->currentClass();
        }

        // Caso 2: (new Class())->method()
        if ($expr instanceof Node\Expr\New_) {
            if ($expr->class instanceof Node\Name) {
                $className = $expr->class->toString();
                return $context->resolveClass($className);
            }
        }

        // Caso 3: Método encadeado ($obj->foo()->bar())
        if ($expr instanceof Node\Expr\MethodCall) {
            // O tipo de retorno de `$a->foo()` so e conhecido pelo padrao de
            // container-dispatch. Fora dele, assumir o tipo do receptor
            // (`$this->repo()->save()` => `ClasseAtual::save`) inventaria uma
            // aresta resolved; a chamada vira UnresolvedCall.
            if ($expr->name instanceof Node\Identifier) {
                $factoryMethod = $expr->name->toString();
                $baseClass = $this->inferClass($expr->var, $context, $factoryMethod);

                if ($baseClass !== null) {
                    // Builder fluente da propria classe: `return $this` / retorno self|static.
                    if ($baseClass === $context->currentClass() && $context->isSelfReturningMethod($factoryMethod)) {
                        return $baseClass;
                    }

                    return $this->resolveFluentReturnClass($baseClass, $factoryMethod, $targetMethod);
                }
            }

            return null;
        }

        // Caso 4: Property encadeada ($this->property->method())
        if ($expr instanceof Node\Expr\PropertyFetch) {
            if (
                $expr->var instanceof Node\Expr\Variable &&
                $expr->var->name === 'this' &&
                $expr->name instanceof Node\Identifier
            ) {
                // Tipo declarado da propriedade (propriedade tipada, promovida ou atribuída
                // de um parâmetro/propriedade tipado). Sem tipo: não adivinhar. A chamada vira UnresolvedCall; assumir
                // "mesma classe" inventaria arestas para métodos homônimos.
                return $context->getPropertyType($expr->name->toString());
            }

            // `$x->prop->method()` / `$this->a->b->method()`: o tipo de `prop` não é o
            // de `$x`. Sem tipo de propriedade conhecido para esse receptor, não adivinhar.
            return null;
        }

        // Caso 5: Static property (Class::$instance->method())
        if ($expr instanceof Node\Expr\StaticPropertyFetch) {
            if ($expr->class instanceof Node\Name) {
                $className = $expr->class->toString();
                return $context->resolveClass($className);
            }
        }

        // Caso 6: Variable with a known type: typed parameter of the current method/function
        // (ParameterTypeBinder) or `$var = new Foo()` (LocalAssignVisitor).
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name) && $expr->name !== 'this') {
            return $context->getLocalVariableType($expr->name);
        }

        // Casos não suportados
        return null;
    }

    /**
     * Resolves chained fluent returns for known container-dispatch patterns.
     *
     * Example:
     *   $container->analyzeBugs()->execute()
     * infers:
     *   FlowEngine\Application\UseCase\AnalyzeBugs::execute
     */
    private function resolveFluentReturnClass(string $baseClass, string $factoryMethod, ?string $targetMethod): ?string
    {
        if ($targetMethod !== 'execute') {
            return null;
        }

        if (!str_ends_with($baseClass, '\\Bootstrap\\Container')) {
            return null;
        }

        $root = substr($baseClass, 0, -strlen('\\Bootstrap\\Container'));
        if ($root === '') {
            return null;
        }

        return $root . '\\Application\\UseCase\\' . ucfirst($factoryMethod);
    }
}
