<?php

namespace App;

class Notifier
{
    private Mailer $mailer;

    private $untyped;

    public function __construct(private Logger $logger)
    {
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
}
