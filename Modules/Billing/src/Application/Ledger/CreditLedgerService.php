<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditEntryDraft;
use Billing\Contracts\CreditEntryType;
use Billing\Contracts\CreditLedger;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Domain\Models\ModelSnapshot;

final readonly class CreditLedgerService implements CreditLedger
{
    public function __construct(private AppendEntry|false|null $append = null) {}

    public function append(CreditEntryDraft $draft): CreditEntryData
    {
        return $this->inTransaction(fn (): CreditEntryData => \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->append, \Billing\Application\Ledger\AppendEntry::class)->execute(draft: $draft)->toData());
    }

    public function consume(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData {
        return $this->append(new CreditEntryDraft(
            accountId: $accountId,
            delta: $this->negative($amount),
            entryType: CreditEntryType::Consume,
            referenceType: $referenceType,
            referenceId: $referenceId,
            actorId: $actorId,
        ));
    }

    public function grant(
        string $accountId,
        string $amount,
        ?string $periodKey = null,
        ?string $actorId = null,
    ): CreditEntryData {
        return $this->append(new CreditEntryDraft(
            accountId: $accountId,
            delta: $this->positive($amount),
            entryType: CreditEntryType::PlanGrant,
            periodKey: $periodKey,
            actorId: $actorId,
        ));
    }

    public function purchase(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData {
        return $this->append(new CreditEntryDraft(
            accountId: $accountId,
            delta: $this->positive($amount),
            entryType: CreditEntryType::Purchase,
            referenceType: $referenceType,
            referenceId: $referenceId,
            actorId: $actorId,
        ));
    }

    public function refund(
        string $accountId,
        string $amount,
        string $referenceType,
        string $referenceId,
        ?string $actorId = null,
    ): CreditEntryData {
        return $this->append(new CreditEntryDraft(
            accountId: $accountId,
            delta: $this->negative($amount),
            entryType: CreditEntryType::Refund,
            referenceType: $referenceType,
            referenceId: $referenceId,
            actorId: $actorId,
        ));
    }

    /**
     * @param  numeric-string  $delta
     */
    public function adjustment(
        string $accountId,
        string $delta,
        string $comment,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $actorId = null,
    ): CreditEntryData {
        if ($comment === '') {
            throw new LogicException('Adjustment comment is required.');
        }

        return $this->append(new CreditEntryDraft(
            accountId: $accountId,
            delta: $delta,
            entryType: CreditEntryType::Adjustment,
            referenceType: $referenceType,
            referenceId: $referenceId,
            comment: $comment,
            actorId: $actorId,
        ));
    }

    public function expiry(
        string $accountId,
        string $amount,
        ?string $periodKey = null,
        ?string $actorId = null,
    ): CreditEntryData {
        return $this->append(new CreditEntryDraft(
            accountId: $accountId,
            delta: $this->negative($amount),
            entryType: CreditEntryType::Expiry,
            periodKey: $periodKey,
            actorId: $actorId,
        ));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function inTransaction(Closure $operation): mixed
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.ledger.creditledgerservice.inTransaction');
        if (DB::transactionLevel() >= 1) {
            return $operation();
        }

        /** @var T */
        return DB::transaction($operation);
    }

    /** @return numeric-string */
    private function positive(string $amount): string
    {
        $normalized = $this->normalizeAmount($amount);

        return bccomp($normalized, '0', 4) < 0 ? bcmul($normalized, '-1', 4) : $normalized;
    }

    /** @return numeric-string */
    private function negative(string $amount): string
    {
        $positive = $this->positive($amount);

        return bccomp($positive, '0', 4) === 0 ? $positive : bcmul($positive, '-1', 4);
    }

    /** @return numeric-string */
    private function normalizeAmount(string $amount): string
    {
        if (! is_numeric($amount)) {
            throw new LogicException('Ledger amount must be numeric.');
        }

        return ModelSnapshot::numericString($amount);
    }
}
