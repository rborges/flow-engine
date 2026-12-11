<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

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
 * Limitações:
 * - Não resolve tipo de variáveis arbitrárias ($var->method())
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

        // Tentar inferir a classe sendo chamada
        $calledClass = $this->inferClass($node->var, $context, $calledMethod);

        if (!$calledClass) {
            $this->recordUnresolved($node, $calledMethod, $context);
            return;
        }

        // Criar edge
        $fromId = $context->currentNodeId();
        $toId = $calledClass . '::' . $calledMethod;

        $context->addEdge(new \FlowEngine\Domain\Flow\Edge(
            $fromId,
            $toId,
            $calledMethod,
            'method_call'
        ));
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
     * Limitações:
     * - Não resolve type hints
     * - Não resolve variáveis ($var->method())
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
                // Tipo declarado da propriedade (via parâmetros do __construct).
                // Sem tipo: não adivinhar. A chamada vira UnresolvedCall; assumir
                // "mesma classe" inventaria arestas para métodos homônimos.
                return $context->getPropertyType($expr->name->toString());
            }

            // Tentar resolver recursivamente
            return $this->inferClass($expr->var, $context, $targetMethod);
        }

        // Caso 5: Static property (Class::$instance->method())
        if ($expr instanceof Node\Expr\StaticPropertyFetch) {
            if ($expr->class instanceof Node\Name) {
                $className = $expr->class->toString();
                return $context->resolveClass($className);
            }
        }

        // Caso 6: Variable with a known type.
        //
        // Two sources of type information are checked in priority order:
        //   a) Local variable: $var = new Foo() tracked by LocalAssignVisitor.
        //   b) Constructor parameter: __construct(Foo $bar) tracked by MethodVisitor.
        //      This covers both promoted properties and non-promoted params used
        //      directly in the constructor body (e.g. $validator->validate()).
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name) && $expr->name !== 'this') {
            $type = $context->getLocalVariableType($expr->name)
                 ?? $context->getPropertyType($expr->name);
            if ($type !== null) {
                return $type;
            }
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
