<?php

declare(strict_types=1);

namespace Billing\Application\Grants;

use Billing\Contracts\CreditLedger;
use Billing\Domain\Events\GrantApplied;
use Billing\Domain\Events\GrantExpired;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ResetGrants
{
    public function __construct(
        private SettingsPort $settings,
        private CreditLedger $ledger,
        private AccountRowLock $lock,
        private ComputeGrantRemainder $remainder,
        private EntitlementRepository $entitlements,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /** @return list<string> */
    public function detectAccountsWithoutGrant(): array
    {
        return $this->tenant->runPlatform(
            fn (): array => $this->entitlements->accountIdsWithoutAiCreditsEntitlement(),
        );
    }

    public function execute(?string $periodKey = null): int
    {
        return $this->tenant->runPlatform(function () use ($periodKey): int {
            $purchasedExpiryMonths = ModelSnapshot::intFromScalar($this->settings->resolve(key: 'billing.purchased_expiry_months'));
            if ($purchasedExpiryMonths > 0) {
                throw new GrantsEscalationException(reason: 'billing.purchased_expiry_months_unsupported');
            }

            $periodKey ??= now()->format('Y-m');
            $periodStart = CarbonImmutable::createFromFormat('Y-m', $periodKey);
            if ($periodStart === null) {
                throw new \LogicException('Invalid grant period key.');
            }
            $previousPeriodKey = $periodStart->subMonth()->format('Y-m');
            $processed = 0;

            foreach ($this->entitlements->enabledAiCreditsEntitlements() as $entitlement) {
                $account = CreditAccount::query()->find($entitlement->account_id);
                if ($account === null) {
                    continue;
                }

                $schoolId = $this->entitlements->schoolIdForAccount(account: $account);
                /** @var numeric-string $grantValue */
                $grantValue = ModelSnapshot::numericFromScalar($entitlement->value);

                $resetAccount = function () use (
                    $account,
                    $periodKey,
                    $previousPeriodKey,
                    $grantValue,
                    $schoolId,
                ): void {
                    DB::transaction(function () use (
                        $account,
                        $periodKey,
                        $previousPeriodKey,
                        $grantValue,
                        $schoolId,
                    ): void {
                        $locked = $this->lock->lock(accountId: $account->id);
                        $rollover = ModelSnapshot::stringValue($schoolId === null
                            ? $this->settings->resolve(key: 'billing.grant_rollover')
                            : $this->settings->resolve(
                                key: 'billing.grant_rollover',
                                scopeIds: ['school' => $schoolId],
                            ));

                        if ($rollover === 'none') {
                            $remainder = $this->remainder->execute(
                                accountId: $account->id,
                                periodKey: $previousPeriodKey,
                            );

                            /** @var numeric-string $remainder */
                            $remainder = ModelSnapshot::numericFromScalar($remainder);
                            if (bccomp($remainder, '0', 4) > 0) {
                                $balance = $locked->balance;
                                $expiryAmount = bccomp($remainder, $balance, 4) <= 0 ? $remainder : $balance;

                                if (bccomp($expiryAmount, '0', 4) > 0) {
                                    $expiryEntry = $this->ledger->expiry(
                                        accountId: $account->id,
                                        amount: $expiryAmount,
                                        periodKey: $previousPeriodKey,
                                    );

                                    $this->events->publish(new GrantExpired(
                                        tenant: $this->tenant,
                                        registry: $this->registry,
                                        payload: [
                                            'account_id' => $account->id,
                                            'entry_id' => $expiryEntry->id,
                                            'amount' => (float) $expiryAmount,
                                        ],
                                    ));
                                }
                            }
                        }

                        $grantEntry = $this->ledger->grant(
                            accountId: $account->id,
                            amount: $grantValue,
                            periodKey: $periodKey,
                        );

                        $this->events->publish(new GrantApplied(
                            tenant: $this->tenant,
                            registry: $this->registry,
                            payload: [
                                'account_id' => $account->id,
                                'entry_id' => $grantEntry->id,
                                'delta' => (float) $grantValue,
                                'source' => 'monthly_reset',
                            ],
                        ));
                    });
                };

                if ($schoolId === null) {
                    $resetAccount();
                } else {
                    $this->tenant->runForSchool(schoolId: $schoolId, operation: $resetAccount);
                }

                $processed++;
            }

            return $processed;
        });
    }
}
