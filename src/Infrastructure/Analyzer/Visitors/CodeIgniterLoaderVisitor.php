<?php

declare(strict_types=1);

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor as ParserNodeVisitor;
use PhpParser\NodeVisitorAbstract;

/**
 * CodeIgniter 3: `$this->load->library('mailer')` e `$this->load->model('user_model')`
 * criam a propriedade `$this->mailer` / `$this->user_model` em tempo de execução, sem tipo
 * declarado. Por convenção do framework o nome do arquivo é o nome da classe, então tipamos
 * a propriedade pela classe de mesmo nome.
 *
 * Assinaturas do CI3:
 * - library($library, $params = NULL, $object_name = NULL): propriedade = $object_name, ou
 *   o nome da classe em minúsculas.
 * - model($model, $name = '', $db_conn = FALSE): propriedade = $name, ou o nome do model.
 * - As duas aceitam lista: `['a', 'b']` carrega cada nome, `['nome' => 'alias']` usa o alias.
 *
 * O nome é normalizado como o CI: sem `/` nas pontas e sem `.php`, último segmento do caminho
 * (`sub/mailer` -> `mailer`), primeira letra maiúscula (`Mailer`, `User_model`). A classe é
 * global (CI3 não usa namespace).
 *
 * A classe inteira é varrida ao entrar nela (o load costuma estar no construtor, mas pode vir
 * em qualquer método, antes ou depois do uso), e a cópia `$this->outra = $this->mailer` leva o
 * tipo junto, em qualquer ordem. Propriedade que já tem tipo (declarado ou atribuído) o mantém:
 * o CI_Loader recusa carregar sobre uma propriedade de outra classe.
 *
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
            && self::thisProperty($call->var) === 'load';
    }

    /**
     * @internal
     */
    public function supports(Node $node): bool
    {
        return $node instanceof Node\Stmt\Class_;
    }

    /**
     * Roda depois do ClassVisitor, que define a classe e os tipos declarados das propriedades.
     *
     * @internal
     */
    public function enter(Node $node, VisitorContext $context): void
    {
        /** @var Node\Stmt\Class_ $node */
        if ($context->currentClass() === null || $context->currentClass() === '') {
            return;
        }

        [$calls, $copies] = $this->collect($node);

        $loaded = [];
        foreach ($calls as $call) {
            foreach ($this->loadedProperties($call) as $property => $class) {
                if ($context->getPropertyBinding($property) === null) {
                    $loaded[$property] = $class;
                }
            }
        }

        if ($loaded === []) {
            return;
        }

        // Ponto fixo: cobre cópias encadeadas em qualquer ordem no código.
        do {
            $changed = false;
            foreach ($copies as [$target, $source]) {
                if (!isset($loaded[$target]) && isset($loaded[$source]) && $context->getPropertyBinding($target) === null) {
                    $loaded[$target] = $loaded[$source];
                    $changed = true;
                }
            }
        } while ($changed);

        foreach ($loaded as $property => $class) {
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
     * Chamadas ao loader e cópias `$this->a = $this->b` nos métodos da classe, sem entrar em
     * classe anônima nem função declarada dentro deles (outro `$this`, ou nenhum).
     *
     * @return array{0: list<Node\Expr\MethodCall>, 1: list<array{0: string, 1: string}>}
     */
    private function collect(Node\Stmt\Class_ $class): array
    {
        $collector = new class extends NodeVisitorAbstract {
            /** @var list<Node\Expr\MethodCall> */
            public array $calls = [];

            /** @var list<array{0: string, 1: string}> */
            public array $copies = [];

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Function_) {
                    return ParserNodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if ($node instanceof Node\Expr\MethodCall && CodeIgniterLoaderVisitor::isLoaderCall($node)) {
                    $this->calls[] = $node;
                } elseif ($node instanceof Node\Expr\Assign) {
                    $target = CodeIgniterLoaderVisitor::thisProperty($node->var);
                    $source = CodeIgniterLoaderVisitor::thisProperty($node->expr);
                    if ($target !== null && $source !== null) {
                        $this->copies[] = [$target, $source];
                    }
                }

                return null;
            }
        };

        $traverser = new NodeTraverser($collector);
        foreach ($class->getMethods() as $method) {
            if ($method->stmts !== null) {
                $traverser->traverse($method->stmts);
            }
        }

        return [$collector->calls, $collector->copies];
    }

    /**
     * @return array<string, string> propriedade => classe
     */
    private function loadedProperties(Node\Expr\MethodCall $call): array
    {
        $isModel = strtolower($call->name->toString()) === 'model';
        $first = $this->argument($call, 0, $isModel ? 'model' : 'library');

        if ($first instanceof Node\Expr\Array_) {
            $loaded = [];
            foreach ($first->items as $item) {
                if ($item === null) {
                    continue;
                }
                $key = $this->stringValue($item->key);
                $loaded += $key !== null
                    ? $this->entry($key, $this->stringValue($item->value), $isModel)
                    : $this->entry($this->stringValue($item->value), null, $isModel);
            }

            return $loaded;
        }

        $alias = $this->stringValue($this->argument($call, $isModel ? 1 : 2, $isModel ? 'name' : 'object_name'));

        return $this->entry($this->stringValue($first), $alias, $isModel);
    }

    /**
     * @return array<string, string>
     */
    private function entry(?string $literal, ?string $alias, bool $isModel): array
    {
        if ($literal === null) {
            return [];
        }

        $literal = trim($literal, '/');
        if (str_ends_with(strtolower($literal), '.php')) {
            $literal = substr($literal, 0, -4);
        }
        if (preg_match(self::NAME_PATTERN, $literal) !== 1) {
            return [];
        }

        $name = basename($literal);
        $class = ucfirst($name);
        $property = $alias !== null && $alias !== ''
            ? $alias
            : ($isModel ? $name : strtolower($class));

        return [$property => $class];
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

    /**
     * Nome da propriedade em `$this->nome`, ou null.
     *
     * @internal
     */
    public static function thisProperty(Node\Expr $expr): ?string
    {
        return $expr instanceof Node\Expr\PropertyFetch
            && $expr->var instanceof Node\Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
                ? $expr->name->toString()
                : null;
    }
}
