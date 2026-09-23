<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Billing\Application\Alerts\BurnRateAlerts;
use Billing\Application\Alerts\LowBalanceAlerts;
use Billing\Contracts\CreditEntryDraft;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Events\CreditEntryAppended;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Billing\Infrastructure\Ledger\LedgerTailLocator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Support\ResolvedSetting;

final readonly class AppendEntry
{
    public function __construct(
        private AccountRowLock $lock,
        private LedgerTailLocator $tails,
        private ComputeBalanceAfter $balanceAfter,
        private AuditPort $audit,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private SettingsPort $settings,
        private LowBalanceAlerts $lowBalanceAlerts,
        private BurnRateAlerts $burnRateAlerts,
    ) {}

    public function execute(CreditEntryDraft $draft): CreditEntry
    {
        if (bccomp($draft->delta, '0', 4) === 0) {
            throw new LogicException('Ledger delta must be non-zero.');
        }

        if ($draft->entryType === CreditEntryType::Consume
            && ($draft->referenceType === null || $draft->referenceType === '' || $draft->referenceId === null || $draft->referenceId === '')) {
            throw new LogicException('Consume entries require a non-empty reference.');
        }

        if (DB::transactionLevel() < 1) {
            throw new LogicException('CreditLedger append requires an active database transaction.');
        }

        $account = $this->lock->lock(accountId: $draft->accountId);
        $maxRetries = ResolvedSetting::int(
            value: $this->settings->resolve(key: 'billing.ledger_write_max_retries'),
            key: 'billing.ledger_write_max_retries',
        );
        $attempt = 0;

        while (true) {
            try {
                return DB::transaction(fn (): CreditEntry => $this->insert(account: $account, draft: $draft));
            } catch (UniqueConstraintViolationException $exception) {
                if (! $this->isChainConflict($exception)) {
                    throw $exception;
                }

                $attempt++;
                if ($attempt >= $maxRetries) {
                    throw new LogicException('Ledger chain conflict exceeded retry budget.');
                }
            }
        }
    }

    private function isChainConflict(UniqueConstraintViolationException $exception): bool
    {
        foreach (['bil_credit_entries_chain_uniq', 'bil_credit_entries_account_seq_uniq'] as $index) {
            if ($exception->index === $index || str_contains($exception->getMessage(), $index)) {
                return true;
            }
        }

        return false;
    }

    private function insert(CreditAccount $account, CreditEntryDraft $draft): CreditEntry
    {
        $account->refresh();
        $tail = $this->tails->tail(accountId: $draft->accountId);
        $seq = $tail === null ? 1 : $tail->seq + 1;
        $balanceAfter = $this->balanceAfter->execute(account: $account, tail: $tail, delta: $draft->delta);

        if ($draft->entryType === CreditEntryType::Adjustment) {
            $this->audit->write(new AuditRecord(
                action: 'billing.ledger.adjustment',
                actorId: $draft->actorId,
                schoolId: $this->tenant->schoolId(),
                objectType: 'credit_account',
                objectId: $draft->accountId,
                payload: [
                    'delta' => $draft->delta,
                    'comment' => $draft->comment,
                    'reference_type' => $draft->referenceType,
                    'reference_id' => $draft->referenceId,
                ],
            ));
        }

        $entry = CreditEntry::query()->create([
            'account_id' => $draft->accountId,
            'prev_entry_id' => $tail?->id,
            'seq' => $seq,
            'delta' => $draft->delta,
            'balance_after' => $balanceAfter,
            'entry_type' => $draft->entryType->value,
            'reference_type' => $draft->referenceType,
            'reference_id' => $draft->referenceId,
            'subscription_id' => $draft->subscriptionId,
            'period_key' => $draft->periodKey,
            'comment' => $draft->comment,
        ]);

        $account->forceFill(['balance' => $balanceAfter])->save();

        $this->events->publish(new CreditEntryAppended(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: [
                'entry_id' => $entry->id,
                'account_id' => $draft->accountId,
                'entry_type' => $draft->entryType->value,
                'delta' => (float) $draft->delta,
                'balance_after' => (float) $balanceAfter,
            ],
            actor: $draft->actorId === null
                ? ['type' => 'system', 'id' => null]
                : ['type' => 'user', 'id' => $draft->actorId],
        ));

        $this->lowBalanceAlerts->evaluate(accountId: $draft->accountId, balanceAfter: $balanceAfter);

        if ($draft->entryType === CreditEntryType::Consume) {
            $this->burnRateAlerts->afterConsume(accountId: $draft->accountId);
        }

        return $entry;
    }
}
