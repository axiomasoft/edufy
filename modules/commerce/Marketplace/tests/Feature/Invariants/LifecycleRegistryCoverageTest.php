<?php

declare(strict_types=1);

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Marketplace\Application\Ports\Platform\DataLifecycleRegistry;
use Marketplace\Domain\Live\Models\MktRecordingDestruction;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Models\MktPurchase;
use Platform\Domain\Detectors\UncoveredPersonalDataDetector;

require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Payments/support.php';
require_once __DIR__.'/../market-helpers.php';

uses()->group('MarketplaceInvariants');

describe('MarketplaceInvariants D53 lifecycle registry', function (): void {
    it('covers marketplace personal-data models with retention and erasure handlers', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        $models = [
            MktAuthorProfile::class,
            MktPurchase::class,
            MktLiveSession::class,
        ];

        foreach ($models as $model) {
            expect($registry->policyFor(model: $model)->model())->toBe($model)
                ->and($registry->erasureFor(model: $model))->toBeInstanceOf(ErasureHandler::class);
        }

        expect(app(UncoveredPersonalDataDetector::class)->models(models: $models))->toBe([]);
    });

    it('retains ledger rows with a named basis', function (): void {
        $registry = app(DataLifecycleRegistry::class);

        expect($registry->policyFor(model: MktAuthorLedgerEntry::class)->mechanism())->toBe('retain');
    });

    it('purges a sole-student recording, anonymizes purchase subjects, and keeps the ledger row', function (): void {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            seedBillingLedger();
            paymentsSetPaymentDriver(driver: 'fake');
            marketEnsureAdultThreshold();
            marketSeedCommissionSchedule();
        });

        [, , , $listing] = marketPurchaseFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
        $ledgerBefore = MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->count();

        $session = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($listing, $parent): MktLiveSession {
            $file = File::factory()->create([
                'school_id' => null,
                'uploaded_by' => $parent->id,
            ]);

            return MktLiveSession::factory()->forListing($listing)->create([
                'recording_file_id' => $file->id,
                'status' => MktLiveSessionStatus::Completed,
            ]);
        });

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($student): void {
            $registry = app(DataLifecycleRegistry::class);
            $registry->erasureFor(model: MktLiveSession::class)->erase(subjectUserId: $student->id);
            $registry->erasureFor(model: MktPurchase::class)->erase(subjectUserId: $student->id);
        });

        expect($session->refresh()->recording_file_id)->toBeNull()
            ->and(MktRecordingDestruction::query()->where('live_session_id', $session->id)->exists())->toBeTrue()
            ->and($purchase->refresh()->student_id)->not->toBe($student->id)
            ->and($purchase->buyer_id)->toBe($parent->id)
            ->and(MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->count())->toBe($ledgerBefore)
            ->and($session->exists)->toBeTrue();
    });

    it('retains a recording shared with another paid student', function (): void {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            seedBillingLedger();
            paymentsSetPaymentDriver(driver: 'fake');
            marketEnsureAdultThreshold();
            marketSeedCommissionSchedule();
        });

        [, , , $listing] = marketPurchaseFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        $other = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $other->id);
        marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
        marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $other->id);

        $session = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($listing, $parent): MktLiveSession {
            $file = File::factory()->create([
                'school_id' => null,
                'uploaded_by' => $parent->id,
            ]);

            return MktLiveSession::factory()->forListing($listing)->create([
                'recording_file_id' => $file->id,
                'status' => MktLiveSessionStatus::Completed,
            ]);
        });
        $fileId = $session->recording_file_id;

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($student): void {
            app(DataLifecycleRegistry::class)->erasureFor(model: MktLiveSession::class)->erase(subjectUserId: $student->id);
        });

        expect($session->refresh()->recording_file_id)->toBe($fileId)
            ->and(MktRecordingDestruction::query()->where('live_session_id', $session->id)->exists())->toBeFalse();
    });
});
