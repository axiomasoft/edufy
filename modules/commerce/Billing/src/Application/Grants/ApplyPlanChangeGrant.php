<?php

declare(strict_types=1);

namespace Billing\Application\Grants;

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Events\GrantApplied;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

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
        RuntimeOwnerAdmission::requireFor('commerce.application.grants.applyplanchangegrant.execute', 'commerce');
        RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($accountId, $delta, $label, $periodKey): void {
            $mode = ModelSnapshot::stringValue(
                RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'billing.plan_change_grant_mode'),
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
            $schoolId = RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->schoolIdForAccount(account: $account);

            $operation = function () use ($accountId, $delta, $periodKey): void {
                DB::transaction(function () use ($accountId, $delta, $periodKey): void {
                    RuntimeOwnerAdmission::resolveCollaborator($this->lock, AccountRowLock::class)->lock(accountId: $accountId);

                    $entry = RuntimeOwnerAdmission::resolveCollaborator($this->ledger, CreditLedger::class)->grant(
                        accountId: $accountId,
                        amount: $delta,
                        periodKey: $periodKey,
                    );

                    RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new GrantApplied(
                        tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
                        registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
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

            RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
        });
    }
}
