<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * Mapeia as propriedades criadas pelo loader do CodeIgniter para a classe carregada.
 *
 *   $this->load->library('mailer')               → $this->mailer    (Mailer)
 *   $this->load->library('mailer', $cfg, 'mail') → $this->mail      (Mailer)
 *   $this->load->model('user_model', 'users')    → $this->users     (User_model)
 *   $this->channel = $this->mailer               → $this->channel   (Mailer)
 *
 * A classe inteira é varrida ao entrar nela: o load costuma estar no construtor,
 * mas pode vir em qualquer método, antes ou depois do uso.
 *
 * @internal
 */
final class CodeIgniterLoaderVisitor implements NodeVisitor
{
    /**
     * Tipo provisório da aresta: o FlowBuilder só a mantém (como method_call)
     * quando a classe carregada é uma classe do projeto.
     */
    public const PENDING_EDGE_TYPE = 'codeigniter_loaded_call';

    /** Posição do argumento de alias em cada método do loader. */
    private const ALIAS_ARGUMENT = ['library' => 2, 'model' => 1];

    /**
     * @internal
     */
    public function supports(Node $node): bool
    {
        return $node instanceof Node\Stmt\Class_;
    }

    /**
     * @internal
     */
    public function enter(Node $node, VisitorContext $context): void
    {
        /** @var Node\Stmt\Class_ $node */
        if ($context->currentClass() === null) {
            return;
        }

        $finder = new NodeFinder();
        $loaded = [];

        /** @var Node\Expr\MethodCall[] $calls */
        $calls = $finder->find($node->stmts, fn(Node $n) => $this->isLoaderCall($n));
        foreach ($calls as $call) {
            $loaded = array_merge($loaded, $this->loadedProperties($call));
        }

        if ($loaded === []) {
            return;
        }

        $copies = [];
        /** @var Node\Expr\Assign[] $assigns */
        $assigns = $finder->findInstanceOf($node->stmts, Node\Expr\Assign::class);
        foreach ($assigns as $assign) {
            $target = $this->thisProperty($assign->var);
            $source = $this->thisProperty($assign->expr);
            if ($target !== null && $source !== null) {
                $copies[] = [$target, $source];
            }
        }

        // Ponto fixo: cobre cópias encadeadas em qualquer ordem no código.
        do {
            $changed = false;
            foreach ($copies as [$target, $source]) {
                if (!isset($loaded[$target]) && isset($loaded[$source])) {
                    $loaded[$target] = $loaded[$source];
                    $changed = true;
                }
            }
        } while ($changed);

        foreach ($loaded as $property => $class) {
            $context->setLoadedPropertyClass($property, $class);
        }
    }

    /**
     * @internal
     */
    public function leave(Node $node, VisitorContext $context): void
    {
    }

    private function isLoaderCall(Node $node): bool
    {
        return $node instanceof Node\Expr\MethodCall
            && $node->name instanceof Node\Identifier
            && isset(self::ALIAS_ARGUMENT[$node->name->toString()])
            && $this->thisProperty($node->var) === 'load';
    }

    /**
     * @return array<string, string> propriedade => classe
     */
    private function loadedProperties(Node\Expr\MethodCall $call): array
    {
        $kind = $call->name->toString();
        $args = $call->getArgs();
        if ($args === []) {
            return [];
        }

        $first = $args[0]->value;

        if ($first instanceof Node\Scalar\String_) {
            $aliasArg = $args[self::ALIAS_ARGUMENT[$kind]] ?? null;
            $alias = $aliasArg !== null && $aliasArg->value instanceof Node\Scalar\String_
                ? $aliasArg->value->value
                : null;

            return $this->entry($kind, $first->value, $alias);
        }

        // Forma em lote: ['a', 'b'] ou ['nome' => 'alias'].
        if ($first instanceof Node\Expr\Array_) {
            $loaded = [];
            foreach ($first->items as $item) {
                if (!$item instanceof Node\Expr\ArrayItem || !$item->value instanceof Node\Scalar\String_) {
                    continue;
                }
                $loaded = array_merge($loaded, $item->key instanceof Node\Scalar\String_
                    ? $this->entry($kind, $item->key->value, $item->value->value)
                    : $this->entry($kind, $item->value->value, null));
            }

            return $loaded;
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    private function entry(string $kind, string $name, ?string $alias): array
    {
        $name = trim($name, '/');
        if (str_ends_with(strtolower($name), '.php')) {
            $name = substr($name, 0, -4);
        }

        $slash = strrpos($name, '/');
        $base = $slash === false ? $name : substr($name, $slash + 1);
        if ($base === '') {
            return [];
        }

        // Como o CI_Loader: biblioteca vira propriedade em minúsculas; model mantém o nome.
        $property = $alias !== null && $alias !== ''
            ? $alias
            : ($kind === 'library' ? strtolower($base) : $base);

        return [$property => ucfirst($base)];
    }

    private function thisProperty(Node\Expr $expr): ?string
    {
        if ($expr instanceof Node\Expr\PropertyFetch
            && $expr->var instanceof Node\Expr\Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Node\Identifier
        ) {
            return $expr->name->toString();
        }

        return null;
    }
}
