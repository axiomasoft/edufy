<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Moderation;

/** Local consumer copy of Moderation/Contracts/PrescreenGate (owner: moderation); disposition api (C5.1: wire client Infrastructure/Clients/Moderation). */
interface PrescreenGate
{
    /**
     * Runs sockit.moderation.prescreen v1.2 against pending content.
     *
     * @param  array<string, mixed>  $request
     * @return array{state: string, published_body?: string, original_body?: string, case_id?: string, request_id?: string, reasons?: list<string>, unconfigured?: bool}
     */
    public function screen(array $request): array;

    /**
     * Applies a human or async resolution to HELD content.
     *
     * @param  array<string, mixed>  $resolution
     * @return array{state: string, published_body?: string, reasons?: list<string>}
     */
    public function resolveHeld(array $resolution): array;
}
