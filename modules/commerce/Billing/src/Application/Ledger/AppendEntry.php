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
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Billing\Application\Ports\Platform\ResolvedSetting;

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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.ledger.appendentry.execute');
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

        $account = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->lock, \Billing\Infrastructure\Ledger\AccountRowLock::class)->lock(accountId: $draft->accountId);
        $maxRetries = ResolvedSetting::int(
            value: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.ledger_write_max_retries'),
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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.ledger.appendentry.insert');
        $account->refresh();
        $tail = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tails, \Billing\Infrastructure\Ledger\LedgerTailLocator::class)->tail(accountId: $draft->accountId);
        $seq = $tail === null ? 1 : $tail->seq + 1;
        $balanceAfter = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->balanceAfter, \Billing\Application\Ledger\ComputeBalanceAfter::class)->execute(account: $account, tail: $tail, delta: $draft->delta);

        if ($draft->entryType === CreditEntryType::Adjustment) {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->audit, \Edufy\Kernel\Audit\AuditPort::class)->write(new AuditRecord(
                action: 'billing.ledger.adjustment',
                actorId: $draft->actorId,
                schoolId: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->schoolId(),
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

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new CreditEntryAppended(
            tenant: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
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

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->lowBalanceAlerts, \Billing\Application\Alerts\LowBalanceAlerts::class)->evaluate(accountId: $draft->accountId, balanceAfter: $balanceAfter);

        if ($draft->entryType === CreditEntryType::Consume) {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->burnRateAlerts, \Billing\Application\Alerts\BurnRateAlerts::class)->afterConsume(accountId: $draft->accountId);
        }

        return $entry;
    }
}
