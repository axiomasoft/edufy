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

it('admits, captures once with single ledger debit, and releases proven-not-sent package invocations through canonical Commerce owners', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $service = app(SettlePackageUsage::class);
        $op1 = (string) Str::uuid7();

        $admitted = $service->admit('ai', $op1, 'hash-op1', $this->account->id, 30000, 'ai.run:tutor', 300);
        $replayedAdmit = $service->admit('ai', $op1, 'hash-op1', $this->account->id, 30000, 'ai.run:tutor', 300);

        expect($admitted->allowed)->toBeTrue()
            ->and($admitted->status)->toBe('reserved')
            ->and($replayedAdmit->replayed)->toBeTrue()
            ->and($replayedAdmit->reservationId)->toBe($admitted->reservationId);

        // Replacement chain anomaly (version 1 with non-null supersedesEventId) is refused without capturing.
        $invalidChain = $service->captureKnown(
            callerService: 'ai',
            reservationId: (string) $admitted->reservationId,
            usageEventId: 'evt-1',
            usageVersion: 1,
            certainty: 'actual',
            stage: 'complete',
            requestCount: 1,
            amountMinor: 25000,
            supersedesEventId: 'evt-0',
        );
        expect($invalidChain->allowed)->toBeFalse()
            ->and($invalidChain->status)->toBe('invalid_replacement_chain');

        // Valid actual/complete capture settles the reservation and debits balance once.
        $captured = $service->captureKnown(
            callerService: 'ai',
            reservationId: (string) $admitted->reservationId,
            usageEventId: 'evt-1',
            usageVersion: 1,
            certainty: 'actual',
            stage: 'complete',
            requestCount: 1,
            amountMinor: 25000,
        );
        $replayCapture = $service->captureKnown(
            callerService: 'ai',
            reservationId: (string) $admitted->reservationId,
            usageEventId: 'evt-1',
            usageVersion: 1,
            certainty: 'actual',
            stage: 'complete',
            requestCount: 1,
            amountMinor: 25000,
        );

        expect($captured->allowed)->toBeTrue()
            ->and($captured->status)->toBe('captured')
            ->and($captured->capturedMinor)->toBe(25000)
            ->and($replayCapture->replayed)->toBeTrue()
            ->and($this->account->refresh()->balance)->toBe('7.5000');

        // Proven-not-sent invocation releases reservation without debiting balance.
        $op2 = (string) Str::uuid7();
        $admitted2 = $service->admit('ai', $op2, 'hash-op2', $this->account->id, 20000, 'ai.run:tutor', 300);
        $released = $service->releaseProvenNotSent(
            callerService: 'ai',
            reservationId: (string) $admitted2->reservationId,
            stage: 'refused',
            requestCount: 0,
            possibleCost: false,
            provenNotSentReason: 'pre_dispatch_policy_denied',
        );

        expect($released->allowed)->toBeTrue()
            ->and($released->status)->toBe('released')
            ->and(Reservation::query()->findOrFail($admitted2->reservationId)->state)->toBe('released')
            ->and($this->account->refresh()->balance)->toBe('7.5000');
    });
});
