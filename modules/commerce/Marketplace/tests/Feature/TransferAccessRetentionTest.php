<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Contingent\Contracts\TransferProcess;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Marketplace\Application\Ports\Notifications\NotificationCategory;
use Marketplace\Application\Ports\Notifications\NotificationChannel;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktPurchase;
use Notifications\Domain\Models\NotificationPreference;
use Tests\Support\EnrollmentOrderFixture;
use Tests\Support\Scenarios\TransferWorld;
use Tests\TestCase;

require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Payments/support.php';
require_once __DIR__.'/market-helpers.php';

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->seed(DatabaseSeeder::class);
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        seedBillingLedger();
        paymentsSetPaymentDriver(driver: 'fake');
        marketEnsureAdultThreshold();
        marketSeedCommissionSchedule();
    });
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    app(TenantContext::class)->clear();
    paymentsSetPaymentDriver(driver: null);
});

it('SC-MARKET-002 keeps paid marketplace access after a real school transfer', function (): void {
    $world = TransferWorld::withSchools('A', 'B', 'C');
    $world->student->forceFill(['birth_date' => marketMinorBirthDate()])->save();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $world->student->id);

    foreach ([$world->student, $parent, ...array_map(fn (string $key): User => $world->school($key)->actor, ['A', 'B', 'C'])] as $user) {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create([
                'user_id' => $user->id,
                'category' => NotificationCategory::Enrollment,
                'channel' => $channel,
                'is_enabled' => $channel === NotificationChannel::InApp,
            ]);
        }
    }

    [, , , $listing] = marketPurchaseFixture();
    $purchase = marketPaidPurchase(
        listingId: $listing->id,
        buyerId: $parent->id,
        studentId: $world->student->id,
    );
    $before = $purchase->getRawOriginal();

    p54CompleteMarketplaceTransfer($world);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($before, $purchase, $world): void {
        $fresh = MktPurchase::query()->findOrFail($purchase->id);

        expect($fresh->status)->toBe(MktPurchaseStatus::Paid)
            ->and($fresh->student_id)->toBe($world->student->id)
            ->and($fresh->buyer_id)->toBe($before['buyer_id'])
            ->and($fresh->listing_id)->toBe($before['listing_id'])
            ->and($fresh->payment_id)->toBe($before['payment_id'])
            ->and($fresh->paid_at?->toISOString())->toBe($purchase->paid_at?->toISOString())
            ->and(MktAuthorLedgerEntry::query()
                ->where('purchase_id', $purchase->id)
                ->where('entry_type', MktLedgerEntryType::SaleIncome->value)
                ->count())->toBe(1);
    });
});

function p54CompleteMarketplaceTransfer(TransferWorld $world): void
{
    $transferId = $world->school('A')->run(function () use ($world): string {
        $process = app(TransferProcess::class);
        $id = $process->initiate([
            'student_id' => $world->student->id,
            'from_school_id' => $world->schoolIds['A'],
            'to_school_id' => $world->schoolIds['B'],
        ], $world->actorIds['A']);
        $process->fire('transfer.submit', $id, [], $world->actorIds['A']);
        $process->fire('transfer.donor_release', $id, EnrollmentOrderFixture::payload(['agreed_exit_date' => '2026-09-15'], edge: 'transfer.donor_release', subjectId: $id), $world->actorIds['A']);

        return $id;
    });

    $world->school('B')->run(function () use ($transferId, $world): void {
        $process = app(TransferProcess::class);
        $process->fire('transfer.accept', $transferId, EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $transferId), $world->actorIds['B']);
        $process->fire('transfer.complete', $transferId, [], $world->actorIds['B']);
    });
}
