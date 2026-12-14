<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;

/**
 * CodeIgniter 3: `$this->load->library('mailer')` e `$this->load->model('user_model')`
 * criam a propriedade `$this->mailer` / `$this->user_model` em tempo de execução, sem tipo
 * declarado. Por convenção do framework o nome do arquivo é o nome da classe, então tipamos
 * a propriedade pela classe de mesmo nome.
 *
 * Assinaturas do CI3:
 * - library($library, $params = NULL, $object_name = NULL): propriedade = $object_name, ou
 *   o nome da classe em minúsculas. `$library` também pode ser uma lista de nomes.
 * - model($model, $name = '', $db_conn = FALSE): propriedade = $name, ou o nome do model.
 *
 * O nome é normalizado como o CI: último segmento do caminho (`sub/mailer` -> `mailer`),
 * primeira letra maiúscula (`Mailer`, `User_model`). A classe é global (CI3 não usa namespace).
 * O visitor vê um arquivo por vez e não sabe se essa classe existe: emite o tipo como
 * `inferred` (convenção, não tipo declarado) e o FlowBuilder descarta a aresta quando não há
 * nó de mesmo nome (sem diferenciar maiúsculas de minúsculas).
 *
 * @internal
 */
final class CodeIgniterLoaderVisitor implements NodeVisitor
{
    private const NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\/[A-Za-z_][A-Za-z0-9_]*)*$/';

    /**
     * `$this->load->library(...)` / `$this->load->model(...)`.
     */
    public static function isLoaderCall(Node\Expr\MethodCall $call): bool
    {
        return $call->name instanceof Node\Identifier
            && in_array(strtolower($call->name->toString()), ['library', 'model'], true)
            && $call->var instanceof Node\Expr\PropertyFetch
            && $call->var->var instanceof Node\Expr\Variable
            && $call->var->var->name === 'this'
            && $call->var->name instanceof Node\Identifier
            && $call->var->name->toString() === 'load';
    }

    /**
     * @internal
     */
    public function supports(Node $node): bool
    {
        return $node instanceof Node\Expr\MethodCall && self::isLoaderCall($node);
    }

    /**
     * @internal
     */
    public function enter(Node $node, VisitorContext $context): void
    {
        /** @var Node\Expr\MethodCall $node */
        if ($context->currentClass() === null) {
            return;
        }

        $isModel = strtolower($node->name->toString()) === 'model';

        $names = $this->loadedNames($this->argument($node, 0, $isModel ? 'model' : 'library'), $isModel);
        if ($names === []) {
            return;
        }

        // Alias só faz sentido para um nome só (uma lista de bibliotecas não tem alias).
        $alias = count($names) === 1 && !$this->argument($node, 0, $isModel ? 'model' : 'library') instanceof Node\Expr\Array_
            ? $this->stringValue($this->argument($node, $isModel ? 1 : 2, $isModel ? 'name' : 'object_name'))
            : null;

        foreach ($names as $name) {
            $class = ucfirst($name);
            $property = $alias !== null && $alias !== ''
                ? $alias
                : ($isModel ? $name : strtolower($class));

            $context->setPropertyBinding($property, new TypeBinding([$class], inferred: true));
        }
    }

    /**
     * @internal
     */
    public function leave(Node $node, VisitorContext $context): void
    {
        // Nothing to do
    }

    /**
     * Nomes de classe (último segmento do caminho) de um literal ou lista de literais.
     *
     * @return string[]
     */
    private function loadedNames(?Node\Expr $argument, bool $isModel): array
    {
        $literals = [];
        if ($argument instanceof Node\Expr\Array_ && !$isModel) {
            foreach ($argument->items as $item) {
                $literals[] = $this->stringValue($item?->value);
            }
        } else {
            $literals[] = $this->stringValue($argument);
        }

        $names = [];
        foreach ($literals as $literal) {
            if ($literal === null || preg_match(self::NAME_PATTERN, $literal) !== 1) {
                continue;
            }
            $names[] = basename($literal);
        }

        return $names;
    }

    private function argument(Node\Expr\MethodCall $call, int $position, string $name): ?Node\Expr
    {
        foreach ($call->args as $index => $arg) {
            if (!$arg instanceof Node\Arg) {
                continue;
            }
            if ($arg->name !== null ? $arg->name->toString() === $name : $index === $position) {
                return $arg->value;
            }
        }

        return null;
    }

    private function stringValue(?Node\Expr $expr): ?string
    {
        return $expr instanceof Node\Scalar\String_ ? $expr->value : null;
    }
}
