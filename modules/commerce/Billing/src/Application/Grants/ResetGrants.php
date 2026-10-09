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
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class ResetGrants
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private CreditLedger|false|null $ledger = null,
        private AccountRowLock|false|null $lock = null,
        private ComputeGrantRemainder|false|null $remainder = null,
        private EntitlementRepository|false|null $entitlements = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /** @return list<string> */
    public function detectAccountsWithoutGrant(): array
    {
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(
            fn (): array => \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \Billing\Infrastructure\Entitlements\EntitlementRepository::class)->accountIdsWithoutAiCreditsEntitlement(),
        );
    }

    public function execute(?string $periodKey = null): int
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.grants.resetgrants.execute');
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($periodKey): int {
            $purchasedExpiryMonths = ModelSnapshot::intFromScalar(\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.purchased_expiry_months'));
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

            foreach (\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \Billing\Infrastructure\Entitlements\EntitlementRepository::class)->enabledAiCreditsEntitlements() as $entitlement) {
                $account = CreditAccount::query()->find($entitlement->account_id);
                if ($account === null) {
                    continue;
                }

                $schoolId = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->entitlements, \Billing\Infrastructure\Entitlements\EntitlementRepository::class)->schoolIdForAccount(account: $account);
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
                        $locked = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->lock, \Billing\Infrastructure\Ledger\AccountRowLock::class)->lock(accountId: $account->id);
                        $rollover = ModelSnapshot::stringValue($schoolId === null
                            ? \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.grant_rollover')
                            : \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(
                                key: 'billing.grant_rollover',
                                scopeIds: ['school' => $schoolId],
                            ));

                        if ($rollover === 'none') {
                            $remainder = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->remainder, \Billing\Application\Grants\ComputeGrantRemainder::class)->execute(
                                accountId: $account->id,
                                periodKey: $previousPeriodKey,
                            );

                            /** @var numeric-string $remainder */
                            $remainder = ModelSnapshot::numericFromScalar($remainder);
                            if (bccomp($remainder, '0', 4) > 0) {
                                $balance = $locked->balance;
                                $expiryAmount = bccomp($remainder, $balance, 4) <= 0 ? $remainder : $balance;

                                if (bccomp($expiryAmount, '0', 4) > 0) {
                                    $expiryEntry = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \Billing\Contracts\CreditLedger::class)->expiry(
                                        accountId: $account->id,
                                        amount: $expiryAmount,
                                        periodKey: $previousPeriodKey,
                                    );

                                    \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new GrantExpired(
                                        tenant: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
                                        registry: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
                                        payload: [
                                            'account_id' => $account->id,
                                            'entry_id' => $expiryEntry->id,
                                            'amount' => (float) $expiryAmount,
                                        ],
                                    ));
                                }
                            }
                        }

                        $grantEntry = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \Billing\Contracts\CreditLedger::class)->grant(
                            accountId: $account->id,
                            amount: $grantValue,
                            periodKey: $periodKey,
                        );

                        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new GrantApplied(
                            tenant: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
                            registry: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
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
                    \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $schoolId, operation: $resetAccount);
                }

                $processed++;
            }

            return $processed;
        });
    }
}
