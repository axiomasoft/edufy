<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

interface ReservationCoordinatorPort
{
    public function reserve(ReserveCallCommand $cmd): MeteringRecord;

    public function markDispatching(string $callId, string $dispatchKey, int $fence, int $attemptNo = 1): MeteringRecord;

    public function markUnknown(string $callId): MeteringRecord;

    public function release(ReleaseCallCommand $cmd): MeteringRecord;

    public function settle(SettleCallCommand $cmd): MeteringRecord;

    public function settleConservatively(string $callId, string $reason): MeteringRecord;

    public function reconcileLateReceipt(string $callId, VerifiedReceipt $receipt): MeteringRecord;

    public function markPlatformAbsorbed(string $callId, string $actor, string $note, string $receiptSha256): MeteringRecord;
}
