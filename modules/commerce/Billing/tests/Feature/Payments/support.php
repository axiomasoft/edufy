<?php

declare(strict_types=1);

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Mockery\MockInterface;

require_once __DIR__.'/../Ledger/support.php';

function paymentsSchoolAccount(SchoolRef $school, string $balance = '0.0000', ?array $autoTopup = null): CreditAccount
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($school, $balance, $autoTopup): CreditAccount {
        return CreditAccount::factory()->create([
            'holder_type' => $school->getMorphClass(),
            'holder_id' => $school->id,
            'balance' => $balance,
            'auto_topup' => $autoTopup,
        ]);
    });
}

function paymentsCreditPackItems(string $credits = '500.0000', string $amount = '2500.00'): array
{
    return [[
        'label' => 'Credit pack',
        'credits' => $credits,
        'amount' => $amount,
    ]];
}

function paymentsBindSettings(callable $resolver): void
{
    /** @var SettingsPort $realSettings */
    $realSettings = app(SettingsPort::class);
    /** @var MockInterface&SettingsPort $settings */
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->andReturnUsing(
        fn (string $key, array $scopeIds = []) => $resolver(key: $key, scopeIds: $scopeIds, real: $realSettings),
    );
    $settings->shouldReceive('put')->andReturnUsing(fn (...$args) => $realSettings->put(...$args));
    $settings->shouldReceive('forget')->andReturnUsing(fn (...$args) => $realSettings->forget(...$args));
    $settings->shouldReceive('resolveMany')->andReturnUsing(fn (...$args) => $realSettings->resolveMany(...$args));
    $settings->shouldReceive('explain')->andReturnUsing(fn (...$args) => $realSettings->explain(...$args));
    $settings->shouldReceive('registerScope')->andReturnUsing(fn (...$args) => $realSettings->registerScope(...$args));
    $settings->shouldReceive('registerParents')->andReturnUsing(fn (...$args) => $realSettings->registerParents(...$args));
    app()->instance(SettingsPort::class, $settings);
}

function paymentsSetPostpaidInvoicing(SchoolRef $school, bool $enabled): void
{
    paymentsBindSettings(function (string $key, array $scopeIds, SettingsPort $real) use ($school, $enabled): mixed {
        if ($key === 'billing.postpaid_invoicing' && ($scopeIds['school'] ?? null) === $school->id) {
            return $enabled;
        }

        return $real->resolve(key: $key, scopeIds: $scopeIds);
    });
}

function paymentsSetAutoTopupAllowed(SchoolRef $school, bool $allowed): void
{
    paymentsBindSettings(function (string $key, array $scopeIds, SettingsPort $real) use ($school, $allowed): mixed {
        if ($key === 'billing.auto_topup_allowed' && ($scopeIds['school'] ?? null) === $school->id) {
            return $allowed;
        }

        return $real->resolve(key: $key, scopeIds: $scopeIds);
    });
}

function paymentsSetOverduePolicy(string $policy): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(SettingsPort::class)->put(
            key: 'billing.overdue_policy',
            level: 'platform',
            scopeId: null,
            value: $policy,
        ),
    );
}

function paymentsSetPaymentDriver(?string $driver): void
{
    config(['billing.payment.driver' => $driver]);
}
