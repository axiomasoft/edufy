<?php

declare(strict_types=1);

namespace Billing\Application\Grants;

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Events\GrantApplied;
use Billing\Domain\Events\GrantExpired;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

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
        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(),
            fn (): array => RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->accountIdsWithoutAiCreditsEntitlement(),
        );
    }

    public function execute(?string $periodKey = null): int
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.grants.resetgrants.execute', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($periodKey): int {
            $purchasedExpiryMonths = ModelSnapshot::intFromScalar(RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'billing.purchased_expiry_months'));
            if ($purchasedExpiryMonths > 0) {
                throw new GrantsEscalationException(reason: 'billing.purchased_expiry_months_unsupported');
            }

            $periodKey ??= now()->format('Y-m');
            $periodStart = CarbonImmutable::createFromFormat('!Y-m', $periodKey);
            if ($periodStart === null) {
                throw new \LogicException('Invalid grant period key.');
            }
            $previousPeriodKey = $periodStart->subMonth()->format('Y-m');
            $processed = 0;

            foreach (RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->enabledAiCreditsEntitlements() as $entitlement) {
                $account = CreditAccount::query()->find($entitlement->account_id);
                if ($account === null) {
                    continue;
                }

                $schoolId = RuntimeOwnerAdmission::resolveCollaborator($this->entitlements, EntitlementRepository::class)->schoolIdForAccount(account: $account);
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
                        $locked = RuntimeOwnerAdmission::resolveCollaborator($this->lock, AccountRowLock::class)->lock(accountId: $account->id);
                        $rollover = ModelSnapshot::stringValue($schoolId === null
                            ? RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'billing.grant_rollover')
                            : RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
                                key: 'billing.grant_rollover',
                                scopeIds: ['school' => $schoolId],
                            ));

                        if ($rollover === 'none') {
                            $remainder = RuntimeOwnerAdmission::resolveCollaborator($this->remainder, ComputeGrantRemainder::class)->execute(
                                accountId: $account->id,
                                periodKey: $previousPeriodKey,
                            );

                            /** @var numeric-string $remainder */
                            $remainder = ModelSnapshot::numericFromScalar($remainder);
                            if (bccomp($remainder, '0', 4) > 0) {
                                $heldMinor = (string) Reservation::query()->where('account_ref', $account->id)->whereIn('state', ['reserved', 'expired'])->sum('amount_minor');
                                $balance = bcsub($locked->balance, bcdiv($heldMinor, '10000', 4), 4);
                                // Expiry can retire only unencumbered credits; retained obligations remain funded.
                                $expiryAmount = bccomp($remainder, $balance, 4) <= 0 ? $remainder : $balance;

                                if (bccomp($expiryAmount, '0', 4) > 0) {
                                    $expiryEntry = RuntimeOwnerAdmission::resolveCollaborator($this->ledger, CreditLedger::class)->expiry(
                                        accountId: $account->id,
                                        amount: $expiryAmount,
                                        periodKey: $previousPeriodKey,
                                    );

                                    RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new GrantExpired(
                                        tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
                                        registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
                                        payload: [
                                            'account_id' => $account->id,
                                            'entry_id' => $expiryEntry->id,
                                            'amount' => (float) $expiryAmount,
                                        ],
                                    ));
                                }
                            }
                        }

                        $grantEntry = RuntimeOwnerAdmission::resolveCollaborator($this->ledger, CreditLedger::class)->grant(
                            accountId: $account->id,
                            amount: $grantValue,
                            periodKey: $periodKey,
                        );

                        RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new GrantApplied(
                            tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
                            registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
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
                    RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), $resetAccount);
                }

                $processed++;
            }

            return $processed;
        });
    }
}
