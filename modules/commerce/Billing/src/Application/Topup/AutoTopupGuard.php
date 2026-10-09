<?php

declare(strict_types=1);

namespace Billing\Application\Topup;

use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class AutoTopupGuard
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function allows(CreditAccount $account): bool
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.topup.autotopupguard.allows');
        $autoTopup = $account->auto_topup;
        if (! is_array($autoTopup) || ($autoTopup['enabled'] ?? false) !== true) {
            return false;
        }

        $schoolId = $account->holder_type === LegacyMorphTypes::SCHOOL
            ? $account->holder_id
            : null;

        if ($schoolId !== null && ! \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
            schoolId: $schoolId,
            operation: fn (): bool => (bool) \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(
                key: 'billing.auto_topup_allowed',
                scopeIds: ['school' => $schoolId],
            ),
        )) {
            return false;
        }

        if ($this->hasInflightAutoTopup(account: $account)) {
            return false;
        }

        if ($this->blocksTopup(account: $account)) {
            return false;
        }

        return true;
    }

    public function hasInflightAutoTopup(CreditAccount $account): bool
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.topup.autotopupguard.hasInflightAutoTopup');
        return Payment::query()
            ->where('customer_type', $account->holder_type)
            ->where('customer_id', $account->holder_id)
            ->where('status', PaymentStatus::Pending->value)
            ->whereJsonContains('fiscal_receipt', ['_auto_topup' => true])
            ->exists();
    }

    public function blocksTopup(CreditAccount $account): bool
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.topup.autotopupguard.blocksTopup');
        $policy = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.overdue_policy');
        if ($policy !== 'block_topup') {
            return false;
        }

        return Invoice::query()
            ->where('customer_type', $account->holder_type)
            ->where('customer_id', $account->holder_id)
            ->where('status', InvoiceStatus::Overdue->value)
            ->exists();
    }

    public function shouldTrigger(CreditAccount $account): bool
    {
        if (! $this->allows(account: $account)) {
            return false;
        }

        $autoTopup = $account->auto_topup;
        if (! is_array($autoTopup)) {
            return false;
        }

        $threshold = $autoTopup['threshold'] ?? null;
        if (! is_numeric($threshold)) {
            return false;
        }

        return bccomp((string) $account->balance, number_format((float) $threshold, 4, '.', ''), 4) < 0;
    }

    /** @return array{credits: string, amount: string, provider: PaymentProvider}|null */
    public function package(CreditAccount $account): ?array
    {
        $autoTopup = $account->auto_topup;
        if (! is_array($autoTopup)) {
            return null;
        }

        $credits = $autoTopup['package_credits'] ?? null;
        $amount = $autoTopup['package_amount'] ?? null;
        $providerValue = is_string($autoTopup['provider'] ?? null) ? $autoTopup['provider'] : PaymentProvider::Manual->value;
        $provider = PaymentProvider::tryFrom($providerValue) ?? PaymentProvider::Manual;

        if (! is_numeric($credits) || ! is_numeric($amount)) {
            return null;
        }

        return [
            'credits' => number_format((float) $credits, 4, '.', ''),
            'amount' => number_format((float) $amount, 2, '.', ''),
            'provider' => $provider,
        ];
    }

    public function disableAfterFailures(CreditAccount $account): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.topup.autotopupguard.disableAfterFailures');
        $autoTopup = $account->auto_topup;
        if (! is_array($autoTopup)) {
            return;
        }

        $maxFailures = ModelSnapshot::intFromScalar($autoTopup['max_failures'] ?? 3);
        $failures = ModelSnapshot::intFromScalar($autoTopup['failure_count'] ?? 0) + 1;
        $autoTopup['failure_count'] = $failures;

        if ($failures >= $maxFailures) {
            $autoTopup['enabled'] = false;
        }

        $account->forceFill(['auto_topup' => $autoTopup])->save();
    }
}
