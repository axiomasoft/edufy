<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/PrescreenPort (owner: school); owner protocol integration pending. */
interface PrescreenPort
{
    /**
     * Invokes sockit.moderation.prescreen v1.2.
     *
     * @param  array<string, mixed>  $verification
     * @return array{verdict?: 'allow'|'hold'|'reject', request_id?: string, case_id?: string, content_out?: string, reasons?: list<string>, unconfigured?: bool, task_id?: string}
     */
    public function start(array $verification): array;
}
