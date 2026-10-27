<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Moderation;

/** Marketplace prescreen requested directly from the moderation owner. */
interface PrescreenPort
{
    /**
     * Screens submission metadata; the mandatory human review remains authoritative.
     *
     * @param  array<string, mixed>  $verification
     * @return array{verdict?: 'allow'|'hold'|'reject', request_id?: string, case_id?: string, content_out?: string, reasons?: list<string>, unconfigured?: bool, task_id?: string}
     */
    public function start(array $verification): array;
}
