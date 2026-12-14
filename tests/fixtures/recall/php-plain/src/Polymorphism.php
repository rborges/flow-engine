<?php

namespace App;

/**
 * Calls through an interface or an abstract method reach every implementation only as
 * `inferred` (via_interface) edges; a call on a concrete method never fans out to overrides.
 */
interface Channel
{
    public function deliver(): void;
}

final class SmsChannel implements Channel
{
    public function deliver(): void
    {
    }
}

abstract class QueuedChannel implements Channel
{
}

class PushChannel extends QueuedChannel
{
    public function deliver(): void
    {
    }
}

abstract class Report
{
    abstract public function render(): void;

    public function publish(): void
    {
        $this->render();
    }
}

class PdfReport extends Report
{
    public function render(): void
    {
    }
}

class Exporter
{
    public function export(): void
    {
    }
}

class CsvExporter extends Exporter
{
    public function export(): void
    {
    }
}

class Dispatch
{
    public function viaInterface(Channel $channel): void
    {
        $channel->deliver();
    }

    public function viaAbstract(Report $report): void
    {
        $report->render();
    }

    public function exactReceiver(): void
    {
        (new Exporter())->export();
    }

    public function concreteBase(Exporter $exporter): void
    {
        $exporter->export();
    }
}
