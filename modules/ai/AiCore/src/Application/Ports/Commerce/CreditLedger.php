<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditLedger (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
interface CreditLedger
{
    public function append(CreditEntryDraft $draft): CreditEntryData;

    public function consume(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData;

    public function grant(
        string $accountId,
        string $amount,
        ?string $periodKey = null,
        ?string $actorId = null,
    ): CreditEntryData;

    public function purchase(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData;

    public function refund(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData;

    public function adjustment(
        string $accountId,
        string $delta,
        string $comment,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $actorId = null,
    ): CreditEntryData;

    public function expiry(
        string $accountId,
        string $amount,
        ?string $periodKey = null,
        ?string $actorId = null,
    ): CreditEntryData;
}
