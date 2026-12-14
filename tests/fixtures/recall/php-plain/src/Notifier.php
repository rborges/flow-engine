<?php

namespace App;

class Notifier
{
    private Mailer $mailer;

    private $untyped;

    private $copy;

    private $target;

    public function __construct(private Logger $logger)
    {
        $this->copy = $this->logger;
    }

    public function setMailer(Mailer $mailer): void
    {
        $this->mailer = $mailer;
    }

    public function notifyThis(): void
    {
        $this->helper();
    }

    public function notifyNew(): void
    {
        (new Mailer())->send();
    }

    public function notifyPromoted(): void
    {
        $this->logger->write();
    }

    public function notifyParam(Mailer $m): void
    {
        $m->send();
    }

    public function notifyNoLeak(): void
    {
        $m->send();
    }

    public function notifyReassigned(Mailer $m, $other): void
    {
        $m = $other;
        $m->send();
    }

    public function notifyNullable(?Logger $l): void
    {
        $l->write();
    }

    public function notifyUnion(Mailer|Logger $x): void
    {
        $x->send();
    }

    public function notifySelf(self $other): void
    {
        $other->helper();
    }

    public function notifyCopy(): void
    {
        $this->copy->write();
    }

    public function setTarget(Mailer $m): void
    {
        $this->target = $m;
    }

    public function notifyTarget(): void
    {
        $this->target->send();
    }

    public function useLate(): void
    {
        $this->late->write();
    }

    public function notifySetter(): void
    {
        $this->mailer->send();
    }

    public function notifyUntyped(): void
    {
        $this->untyped->send();
    }

    public function viaCallable(): array
    {
        return array_map([$this, 'helper'], [1, 2]);
    }

    public function notifyChained(): void
    {
        $this->repo()->save();
    }

    public function repo()
    {
        return $this->untyped;
    }

    public function helper(): void
    {
    }

    public function send(): void
    {
    }

    public function save(): void
    {
    }

    private Logger $late;
}
