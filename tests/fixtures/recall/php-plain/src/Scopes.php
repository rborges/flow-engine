<?php

namespace App;

/**
 * Receiver typing across scopes: closures, arrow functions, loops, destructuring, catch,
 * properties with divergent types and anonymous classes. Edges that would be invented
 * are listed in expected-absent.json; the proven and inferred ones in the other two files.
 */
class Scopes
{
    private Mailer $typed;

    private $handler;

    public function closureShadow(Mailer $m, array $list): void
    {
        array_map(function ($m) {
            $m->send();
        }, $list);
    }

    public function closureTypedShadow(Mailer $m, array $list): void
    {
        array_map(function (Logger $m) {
            $m->write();
        }, $list);
    }

    public function arrowShadow(Mailer $m, array $list): void
    {
        array_map(fn($m) => $m->send(), $list);
    }

    public function closureImportsOuter(Mailer $m, array $list): void
    {
        array_map(function ($x) use ($m) {
            $m->send();
        }, $list);
    }

    public function foreachShadow(Mailer $x, array $items): void
    {
        foreach ($items as $x) {
            $x->send();
        }
    }

    public function listShadow(Mailer $y, array $pair): void
    {
        [$y] = $pair;
        $y->send();
    }

    public function catchTyped(Mailer $e): void
    {
        try {
            $e->send();
        } catch (Logger $e) {
            $e->write();
        }
    }

    public function nestedCallable(): array
    {
        return array_map([$this->typed->transport, 'send'], [1]);
    }

    public function setHandlerA(Mailer $a): void
    {
        $this->handler = $a;
    }

    public function setHandlerB(Logger $b): void
    {
        $this->handler = $b;
    }

    public function useHandler(): void
    {
        $this->handler->send();
    }

    public function anonymousClass(Mailer $q): void
    {
        $o = new class {
            public function inner(Logger $q): void
            {
            }
        };
        $q->send();
    }
}
