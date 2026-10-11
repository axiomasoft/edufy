<?php

declare(strict_types=1);

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Application\Users\MergeDuplicateAccounts;
use Identity\Domain\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Contracts\RecordAuthorPayout;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Platform\Domain\Models\AuditLog;

/** @return array{User, User, MktAuthorProfile} */
function p510PayoutActors(): array
{
    $actor = User::factory()->create(['is_platform_admin' => true]);
    $author = User::factory()->create();
    $profile = MktAuthorProfile::factory()->create(['user_id' => $author->id]);

    return [$actor, $author, $profile];
}

function p510Purchase(MktAuthorProfile $profile, string $authorAmount): MktPurchase
{
    $listing = MktListing::factory()->create(['author_profile_id' => $profile->id]);

    return MktPurchase::factory()->create([
        'listing_id' => $listing->id,
        'amount' => $authorAmount,
        'commission_rate' => '0.0000',
        'commission_amount' => '0.00',
        'author_amount' => $authorAmount,
        'status' => MktPurchaseStatus::Paid->value,
        'paid_at' => now(),
    ]);
}

function p510Sale(MktAuthorProfile $profile, string $amount): MktPurchase
{
    $purchase = p510Purchase($profile, $amount);
    DB::transaction(fn () => app(AuthorLedger::class)->recordSaleIncome($purchase, $profile->id));

    return $purchase;
}

it('records one confirmed payout and returns the same outcome on retry (SC-MARKET-007, INV-105)', function (): void {
    [$actor, $author, $profile] = p510PayoutActors();
    p510Sale($profile, '100.00');
    $payload = ['provider' => 'bank-ledger', 'confirmed_at' => '2026-09-27T07:30:00Z'];

    [$first, $retry] = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($actor, $author, $payload): array {
        $payouts = app(RecordAuthorPayout::class);

        return [
            $payouts->recordConfirmed($actor->id, $author->id, 'payout-X', $payload, 'RUB', '30.00'),
            $payouts->recordConfirmed($actor->id, $author->id, 'payout-X', $payload, 'RUB', '30.0'),
        ];
    });

    $payout = MktAuthorLedgerEntry::query()->where('entry_type', MktLedgerEntryType::Payout->value)->sole();
    $auditCount = app(TenantContext::class)->runFor(TenantKey::platform(),
        fn (): int => AuditLog::query()->where('action', 'marketplace.author_payout.recorded')->count(),
    );
    expect($retry)->toBe($first)
        ->and($payout->id)->toBe($first)
        ->and($payout->author_profile_id)->toBe($profile->id)
        ->and($payout->delta)->toBe('-30.00')
        ->and($payout->balance_after)->toBe('70.00')
        ->and($payout->payout_reference)->toBe($payload)
        ->and($auditCount)->toBe(1);
});

it('rejects a conflicting reference payload and every non-RUB attempt without effects', function (): void {
    [$actor, $author, $profile] = p510PayoutActors();
    p510Sale($profile, '100.00');
    $payouts = app(RecordAuthorPayout::class);
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $payouts->recordConfirmed(
        $actor->id, $author->id, 'payout-X', ['provider' => 'bank-ledger'], 'RUB', '30.00',
    ));
    $before = MktAuthorLedgerEntry::query()->count();

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect(fn () => $payouts->recordConfirmed(
        $actor->id, $author->id, 'payout-X', ['provider' => 'bank-ledger'], 'RUB', '31.00',
    ))->toThrow(DomainException::class));
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect(fn () => $payouts->recordConfirmed(
        $actor->id, $author->id, 'payout-X', ['provider' => 'different-bank'], 'RUB', '30.00',
    ))->toThrow(DomainException::class));
    foreach (['0.00', '-1.00', '1.001'] as $invalidAmount) {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect(fn () => $payouts->recordConfirmed(
            $actor->id, $author->id, 'invalid-'.$invalidAmount, [], 'RUB', $invalidAmount,
        ))->toThrow(DomainException::class));
    }
    foreach (['payout-new', 'payout-X'] as $reference) {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect(fn () => $payouts->recordConfirmed(
            $actor->id, $author->id, $reference, ['provider' => 'bank-ledger'], 'USD', '30.00',
        ))->toThrow(DomainException::class));
    }

    $payout = MktAuthorLedgerEntry::query()->where('entry_type', MktLedgerEntryType::Payout->value)->sole();
    $auditCount = app(TenantContext::class)->runFor(TenantKey::platform(),
        fn (): int => AuditLog::query()->where('action', 'marketplace.author_payout.recorded')->count(),
    );
    expect(MktAuthorLedgerEntry::query()->count())->toBe($before)
        ->and($payout->balance_after)->toBe('70.00')
        ->and($auditCount)->toBe(1);
});

it('requires platform authority and a canonical author account', function (): void {
    [$actor, $author, $profile] = p510PayoutActors();
    $ordinary = User::factory()->create();
    $canonical = User::factory()->create();
    p510Sale($profile, '100.00');

    expect(fn () => app(RecordAuthorPayout::class)->recordConfirmed(
        $actor->id, $author->id, 'outside-platform', [], 'RUB', '10.00',
    ))->toThrow(AuthorizationException::class);
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect(fn () => app(RecordAuthorPayout::class)->recordConfirmed(
        $ordinary->id, $author->id, 'author-self-report', [], 'RUB', '10.00',
    ))->toThrow(AuthorizationException::class));

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(MergeDuplicateAccounts::class)->merge(
        actorId: $actor->id,
        sourceId: $author->id,
        targetId: $canonical->id,
        confirmedPair: $author->id.':'.$canonical->id,
        evidence: 'confirmed duplicate author account',
    ));
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect(fn () => app(RecordAuthorPayout::class)->recordConfirmed(
        $actor->id, $author->id, 'alias-receiver', [], 'RUB', '10.00',
    ))->toThrow(DomainException::class));

    $auditCount = app(TenantContext::class)->runFor(TenantKey::platform(),
        fn (): int => AuditLog::query()->where('action', 'marketplace.author_payout.recorded')->count(),
    );
    expect(MktAuthorLedgerEntry::query()->where('entry_type', MktLedgerEntryType::Payout->value)->count())->toBe(0)
        ->and($auditCount)->toBe(0);
});

it('rolls back the payout when its audit cannot be recorded', function (): void {
    [$actor, $author, $profile] = p510PayoutActors();
    p510Sale($profile, '100.00');
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andThrow(new RuntimeException('audit unavailable'));
    app()->instance(AuditPort::class, $audit);

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect(fn () => app(RecordAuthorPayout::class)->recordConfirmed(
        $actor->id, $author->id, 'audit-failure', [], 'RUB', '30.00',
    ))->toThrow(RuntimeException::class, 'audit unavailable'));

    expect(MktAuthorLedgerEntry::query()->where('entry_type', MktLedgerEntryType::Payout->value)->count())->toBe(0)
        ->and(MktAuthorLedgerEntry::query()->where('author_profile_id', $profile->id)->sole()->balance_after)->toBe('100.00');
});

it('keeps the RUB-only rule as a direct SQL constraint', function (): void {
    [, , $profile] = p510PayoutActors();

    expect(fn () => DB::transaction(fn () => DB::table('mkt_author_ledger')->insert([
        'id' => (string) Str::uuid7(),
        'author_profile_id' => $profile->id,
        'currency' => 'USD',
        'prev_entry_id' => null,
        'delta' => '-10.00',
        'balance_after' => '-10.00',
        'entry_type' => MktLedgerEntryType::Payout->value,
        'purchase_id' => null,
        'payout_reference_key' => 'sql-non-rub',
        'payout_reference' => '{}',
        'comment' => null,
        'created_at' => now(),
    ])))->toThrow(QueryException::class);

    expect(MktAuthorLedgerEntry::query()->count())->toBe(0);
});
