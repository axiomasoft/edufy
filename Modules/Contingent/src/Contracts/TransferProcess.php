<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface TransferProcess
{
    /**
     * For outbound transfers, reason must name the external recipient (FSM-02 §1/§5.4).
     *
     * @param  array<string, mixed>  $payload
     */
    public function initiate(array $payload, string $actorId): string;

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $transferId, array $payload, string $actorId): string;
}
