<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Billing\Application\Alerts\BurnRateAlerts;
use Billing\Application\Alerts\LowBalanceAlerts;
use Billing\Application\Ports\Platform\ResolvedSetting;
use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Contracts\CreditEntryDraft;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Events\CreditEntryAppended;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Billing\Infrastructure\Ledger\LedgerTailLocator;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class AppendEntry
{
    public function __construct(
        private AccountRowLock|false|null $lock = null,
        private LedgerTailLocator|false|null $tails = null,
        private ComputeBalanceAfter|false|null $balanceAfter = null,
        private AuditPort|false|null $audit = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
        private SettingsPort|false|null $settings = null,
        private LowBalanceAlerts|false|null $lowBalanceAlerts = null,
        private BurnRateAlerts|false|null $burnRateAlerts = null,
    ) {}

    public function execute(CreditEntryDraft $draft): CreditEntry
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.ledger.appendentry.execute', 'commerce');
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

        $account = RuntimeOwnerAdmission::resolveCollaborator($this->lock, AccountRowLock::class)->lock(accountId: $draft->accountId);
        $maxRetries = ResolvedSetting::int(
            value: RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'billing.ledger_write_max_retries'),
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
        RuntimeOwnerAdmission::requireFor('commerce.application.ledger.appendentry.insert', 'commerce');
        $account->refresh();
        $tail = RuntimeOwnerAdmission::resolveCollaborator($this->tails, LedgerTailLocator::class)->tail(accountId: $draft->accountId);
        $seq = $tail === null ? 1 : $tail->seq + 1;
        $balanceAfter = RuntimeOwnerAdmission::resolveCollaborator($this->balanceAfter, ComputeBalanceAfter::class)->execute(account: $account, tail: $tail, delta: $draft->delta);

        if (bccomp($draft->delta, '0', 4) < 0) {
            // Every debit shares the account row lock with reserve/capture. Lease expiry never frees custody.
            $heldMinor = (string) Reservation::query()->where('account_ref', $account->id)
                ->whereIn('state', ['reserved', 'expired'])->sum('amount_minor');
            if (bccomp($balanceAfter, bcdiv($heldMinor, '10000', 4), 4) < 0) {
                throw new LogicException('Ledger debit would spend reserved credits or overdraw the account.');
            }
        }

        if ($draft->entryType === CreditEntryType::Adjustment) {
            RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
                action: 'billing.ledger.adjustment',
                actorId: $draft->actorId,
                schoolId: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId(),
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

        RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new CreditEntryAppended(
            tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
            registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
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

        RuntimeOwnerAdmission::resolveCollaborator($this->lowBalanceAlerts, LowBalanceAlerts::class)->evaluate(accountId: $draft->accountId, balanceAfter: $balanceAfter);

        if ($draft->entryType === CreditEntryType::Consume) {
            RuntimeOwnerAdmission::resolveCollaborator($this->burnRateAlerts, BurnRateAlerts::class)->afterConsume(accountId: $draft->accountId);
        }

        return $entry;
    }
}
