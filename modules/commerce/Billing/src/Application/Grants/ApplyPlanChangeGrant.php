<?php

declare(strict_types=1);

namespace Billing\Application\Grants;

use Billing\Contracts\CreditLedger;
use Billing\Domain\Events\GrantApplied;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Illuminate\Support\Facades\DB;
use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class ApplyPlanChangeGrant
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private CreditLedger|false|null $ledger = null,
        private AccountRowLock|false|null $lock = null,
        private EntitlementRepository|false|null $entitlements = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /** @param numeric-string $delta */
    public function execute(string $accountId, string $delta, string $label, ?string $periodKey = null): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.grants.applyplanchangegrant.execute');
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($accountId, $delta, $label, $periodKey): void {
            $mode = ModelSnapshot::stringValue(
                \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.plan_change_grant_mode'),
                'billing.plan_change_grant_mode must be a string.',
            );
            if ($mode !== 'upgrade_immediate_delta') {
                throw new LogicException('Plan-change grant is disabled by billing.plan_change_grant_mode.');
            }

            if (bccomp($delta, '0', 4) <= 0) {
                throw new LogicException('Plan-change grant delta must be positive.');
            }

            $periodKey ??= now()->format('Y-m').':plan-change:'.$label;
            $account = CreditAccount::query()->findOrFail($accountId);
            $schoolId = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \Billing\Infrastructure\Entitlements\EntitlementRepository::class)->schoolIdForAccount(account: $account);

            $operation = function () use ($accountId, $delta, $periodKey): void {
                DB::transaction(function () use ($accountId, $delta, $periodKey): void {
                    \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->lock, \Billing\Infrastructure\Ledger\AccountRowLock::class)->lock(accountId: $accountId);

                    $entry = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \Billing\Contracts\CreditLedger::class)->grant(
                        accountId: $accountId,
                        amount: $delta,
                        periodKey: $periodKey,
                    );

                    \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new GrantApplied(
                        tenant: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
                        registry: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
                        payload: [
                            'account_id' => $accountId,
                            'entry_id' => $entry->id,
                            'delta' => (float) $delta,
                            'source' => 'plan_change',
                        ],
                    ));
                });
            };

            if ($schoolId === null) {
                $operation();

                return;
            }

            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $schoolId, operation: $operation);
        });
    }
}
