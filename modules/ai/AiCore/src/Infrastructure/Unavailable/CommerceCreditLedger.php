<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\CreditEntryData;
use AiCore\Application\Ports\Commerce\CreditEntryDraft;
use AiCore\Application\Ports\Commerce\CreditLedger;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: commerce capability is not available in the ai service until its C4.2 consumer wiring (pending:C4.2); every call throws before any SQL/IO. */
final class CommerceCreditLedger implements CreditLedger
{
    public function append(CreditEntryDraft $draft): CreditEntryData
    {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger.append', 'commerce', 'pending:C4.2');
    }

    public function consume(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger.consume', 'commerce', 'pending:C4.2');
    }

    public function grant(
        string $accountId,
        string $amount,
        ?string $periodKey = null,
        ?string $actorId = null,
    ): CreditEntryData {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger.grant', 'commerce', 'pending:C4.2');
    }

    public function purchase(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger.purchase', 'commerce', 'pending:C4.2');
    }

    public function refund(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger.refund', 'commerce', 'pending:C4.2');
    }

    public function adjustment(
        string $accountId,
        string $delta,
        string $comment,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $actorId = null,
    ): CreditEntryData {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger.adjustment', 'commerce', 'pending:C4.2');
    }

    public function expiry(
        string $accountId,
        string $amount,
        ?string $periodKey = null,
        ?string $actorId = null,
    ): CreditEntryData {
        throw new CapabilityUnavailable('ai.commerce.credit_ledger.expiry', 'commerce', 'pending:C4.2');
    }
}
