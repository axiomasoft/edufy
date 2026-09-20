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
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ApplyPlanChangeGrant
{
    public function __construct(
        private SettingsPort $settings,
        private CreditLedger $ledger,
        private AccountRowLock $lock,
        private EntitlementRepository $entitlements,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /** @param numeric-string $delta */
    public function execute(string $accountId, string $delta, string $label, ?string $periodKey = null): void
    {
        $this->tenant->runPlatform(function () use ($accountId, $delta, $label, $periodKey): void {
            $mode = ModelSnapshot::stringValue(
                $this->settings->resolve(key: 'billing.plan_change_grant_mode'),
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
            $schoolId = $this->entitlements->schoolIdForAccount(account: $account);

            $operation = function () use ($accountId, $delta, $periodKey): void {
                DB::transaction(function () use ($accountId, $delta, $periodKey): void {
                    $this->lock->lock(accountId: $accountId);

                    $entry = $this->ledger->grant(
                        accountId: $accountId,
                        amount: $delta,
                        periodKey: $periodKey,
                    );

                    $this->events->publish(new GrantApplied(
                        tenant: $this->tenant,
                        registry: $this->registry,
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

            $this->tenant->runForSchool(schoolId: $schoolId, operation: $operation);
        });
    }
}
