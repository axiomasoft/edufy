<?php

declare(strict_types=1);

use Billing\Application\Reservations\SettlePackageUsage;
use Billing\Contracts\PackageUsageSettlementPort;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use Billing\Tests\Support\SyntheticPackageUsageWitness;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    BillingPolicy::forPlatform();
    $this->witness = new SyntheticPackageUsageWitness;
    app()->instance(PackageUsageSettlementPort::class, $this->witness);
    $this->account = app(TenantContext::class)->runFor(
        TenantKey::platform(),
        fn (): CreditAccount => CreditAccount::factory()->create(['balance' => '10.0000']),
    );
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('refuses release or capture on unknown/estimated/partial package outcomes and retains expired holds against competing reserves', function (): void {
    $reservationId = app(TenantContext::class)->runFor(TenantKey::platform(), function (): string {
        $service = app(SettlePackageUsage::class);
        $admitted = $service->admit('ai', (string) Str::uuid7(), 'hash-u1', $this->account->id, 80000, 'ai.run:tutor', 300);

        // Uncertain/estimated/partial outcomes cannot be captured as known actual completion.
        $estimatedCapture = $service->captureKnown(
            callerService: 'ai',
            reservationId: (string) $admitted->reservationId,
            usageEventId: 'evt-est',
            usageVersion: 1,
            certainty: 'estimated',
            stage: 'complete',
            requestCount: 1,
            amountMinor: 50000,
        );
        expect($estimatedCapture->allowed)->toBeFalse()
            ->and($estimatedCapture->status)->toBe('manual_resolution_required');

        // Possible provider cost or post-dispatch failure cannot be released as proven-not-sent.
        $unsafeRelease = $service->releaseProvenNotSent(
            callerService: 'ai',
            reservationId: (string) $admitted->reservationId,
            stage: 'in_flight',
            requestCount: 1,
            possibleCost: true,
            provenNotSentReason: 'worker_timeout',
        );
        expect($unsafeRelease->allowed)->toBeFalse()
            ->and($unsafeRelease->status)->toBe('manual_resolution_required')
            ->and(Reservation::query()->findOrFail($admitted->reservationId)->state)->toBe('reserved');

        return (string) $admitted->reservationId;
    });

    // Advance past lease expiry; unknown hold remains retained and blocks competing overspend.
    $this->travel(305)->seconds();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($reservationId): void {
        $service = app(SettlePackageUsage::class);
        $held = $service->holdUnknown('ai', $reservationId, 'inv-unknown-99', 'provider_outcome_unknown');

        expect($held->allowed)->toBeTrue()
            ->and($held->status)->toBe('retained_expired_unknown')
            ->and($held->metadata['derived_state'])->toBe('expired');

        // Competing reserve exceeding remaining 20000 minor units is denied because the 80000 hold is still retained.
        $competing = $service->admit('ai', (string) Str::uuid7(), 'hash-competing', $this->account->id, 30000, 'ai.run:other', 300);
        expect($competing->allowed)->toBeFalse()
            ->and($competing->status)->toBe('denied');
    });
});
