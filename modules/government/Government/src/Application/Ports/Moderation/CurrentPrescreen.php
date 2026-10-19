<?php

declare(strict_types=1);

namespace Government\Application\Ports\Moderation;

/** Current owner verdict for the persisted Government request, case and documentary revision. */
interface CurrentPrescreen
{
    /** @return array{verdict: 'allow'|'hold'|'reject', request_id: string, reasons: list<string>, case_id?: string} */
    public function current(array $verification): array;
}
