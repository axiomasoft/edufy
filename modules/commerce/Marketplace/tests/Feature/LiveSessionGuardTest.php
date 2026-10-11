<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Marketplace\Application\Ports\Identity\ConsentService;
use Marketplace\Application\Ports\Identity\ConsentType;
use Marketplace\Domain\Live\Actions\CompleteLiveSession;
use Marketplace\Domain\Live\Actions\ScheduleLiveSession;
use Marketplace\Domain\Live\Actions\StartLiveSession;
use Marketplace\Domain\Market\Actions\RefundPurchase;
use Marketplace\Domain\Market\Actions\SuspendAuthor;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Sanction;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/live-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        marketEnsureAdultThreshold();
        marketSeedCommissionSchedule();
    });
    marketBindLiveConferenceProvider(configured: true);
});

it('rejects start when author has an active teaching sanction (F-85)', function (): void {
    [$author, , $profile, $listing] = marketLiveListingFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);
    marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

    $school = School::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $author): void {
        Sanction::query()->create([
            'school_id' => $school->id,
            'user_id' => $author->id,
            'kind' => SanctionKind::TeachingSuspension,
            'issued_by' => User::factory()->create()->id,
            'reason' => 'test',
            'status' => SanctionStatus::Active,
            'starts_at' => now('UTC'),
        ]);
    });

    $session = marketScheduleLiveSession(listing: $listing);

    expect(fn () => app(StartLiveSession::class)->handle(sessionId: $session->id))
        ->toThrow(LogicException::class, 'Author has an active teaching sanction.');
});

it('rejects start when author is not verified', function (): void {
    [$author, $moderator, $profile, $listing] = marketLiveListingFixture();
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SuspendAuthor::class)->handle(
        profileId: $profile->id,
        actorId: $moderator->id,
        reason: 'test',
    ));
    expect(MktAuthorProfile::query()->findOrFail($profile->id)->status)->not->toBe(MktAuthorStatus::Verified);

    $session = marketScheduleLiveSession(listing: $listing);

    expect(fn () => app(StartLiveSession::class)->handle(sessionId: $session->id))
        ->toThrow(LogicException::class, 'Author profile is not verified.');
});

it('rejects disabling recording when a minor has a paid seat', function (): void {
    [$author, , , $listing] = marketLiveListingFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);
    marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(ScheduleLiveSession::class)->handle(
        listingId: $listing->id,
        authorProfileId: $listing->author_profile_id,
        startsAt: CarbonImmutable::now('UTC')->addHour(),
        timezone: 'Europe/Moscow',
        recordingRequired: false,
    )))->toThrow(LogicException::class, 'Recording cannot be disabled while a minor participates.');
});

it('rejects completion without recording file when recording is required (F-96)', function (): void {
    [$author, , , $listing] = marketLiveListingFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);
    marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

    $session = marketScheduleLiveSession(listing: $listing);
    app(StartLiveSession::class)->handle(sessionId: $session->id);

    expect(fn () => app(CompleteLiveSession::class)->handle(sessionId: $session->id))
        ->toThrow(LogicException::class, 'Completed live session requires a recording file.');
});

it('rejects live purchase without listing-scoped consent (inv. 101)', function (): void {
    [, , , $listing] = marketLiveListingFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);

    expect(fn () => marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id))
        ->toThrow(LogicException::class, 'Guard отклонил создание.');
});

it('does not accept consent granted for a different listing', function (): void {
    [, , , $listingA] = marketLiveListingFixture();
    [, , , $listingB] = marketLiveListingFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listingA->id);

    expect(fn () => marketPaidPurchase(listingId: $listingB->id, buyerId: $parent->id, studentId: $student->id))
        ->toThrow(LogicException::class, 'Guard отклонил создание.');
});

it('rejects start when a minor buys after the session was scheduled without recording', function (): void {
    [, , , $listing] = marketLiveListingFixture();
    $session = marketScheduleLiveSessionWithoutRecording(listing: $listing);
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);
    marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

    expect(fn () => app(StartLiveSession::class)->handle(sessionId: $session->id))
        ->toThrow(LogicException::class, 'Recording cannot be disabled while a minor participates.');
});

it('ignores a refunded purchase when deciding whether recording is required', function (): void {
    [, , , $listing] = marketLiveListingFixture();
    $session = marketScheduleLiveSessionWithoutRecording(listing: $listing);
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);
    $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
    app(RefundPurchase::class)->execute(purchaseId: $purchase->id);

    app(StartLiveSession::class)->handle(sessionId: $session->id);

    expect(MktLiveSession::query()->findOrFail($session->id)->status)->toBe(MktLiveSessionStatus::Live);
});

it('does not treat participation consent as distribution consent', function (): void {
    [, , , $listing] = marketLiveListingFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);

    $distribution = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(ConsentService::class)->currentScoped(
        studentId: $student->id,
        type: ConsentType::MarketplaceLiveRecordingDistribution->value,
        scopeType: 'mkt_listings',
        scopeId: $listing->id,
    ));

    expect($distribution)->toBeNull();
});

it('starts once when two calls overlap on the session row lock', function (): void {
    [, , , $listing] = marketLiveListingFixture();
    $session = marketScheduleLiveSession(listing: $listing);
    config(['database.connections.live_peer' => config('database.connections.pgsql')]);
    $peer = DB::connection('live_peer');
    $peer->beginTransaction();
    $peer->select(
        query: 'select pg_advisory_xact_lock(hashtextextended(?, 0))',
        bindings: ['mkt_live_session:'.$session->id],
    );

    try {
        expect(fn () => app(StartLiveSession::class)->handle(sessionId: $session->id))
            ->toThrow(QueryException::class);
    } finally {
        $peer->rollBack();
        DB::purge('live_peer');
    }

    app(StartLiveSession::class)->handle(sessionId: $session->id);
    app(StartLiveSession::class)->handle(sessionId: $session->id);

    expect(MktLiveSession::query()->whereKey($session->id)->where('status', MktLiveSessionStatus::Live->value)->count())->toBe(1);
});

it('completes twice with the same recording without a second transition', function (): void {
    [, , , $listing] = marketLiveListingFixture();
    $session = marketScheduleLiveSession(listing: $listing);
    app(StartLiveSession::class)->handle(sessionId: $session->id);
    $fileId = app(TenantContext::class)->runFor(TenantKey::platform(), function (): string {
        $uploader = User::factory()->create();

        return File::factory()->create([
            'school_id' => null,
            'uploaded_by' => $uploader->id,
        ])->id;
    });

    app(CompleteLiveSession::class)->handle(sessionId: $session->id, recordingFileId: $fileId);
    app(CompleteLiveSession::class)->handle(sessionId: $session->id, recordingFileId: $fileId);

    $stored = MktLiveSession::query()->findOrFail($session->id);
    expect($stored->status)->toBe(MktLiveSessionStatus::Completed)
        ->and($stored->recording_file_id)->toBe($fileId);
});

it('rejects start when conference provider is not configured (fail-closed)', function (): void {
    marketBindLiveConferenceProvider(configured: false);
    [, , , $listing] = marketLiveListingFixture();
    $session = marketScheduleLiveSession(listing: $listing);

    expect(fn () => app(StartLiveSession::class)->handle(sessionId: $session->id))
        ->toThrow(LogicException::class, 'Live conference provider is not configured.');
});

// Negative ritual (a): removing sanction guard must fail F-85 — restore LiveSessionGuard sanction check before merge.
// Negative ritual (г): removing completion recording guard must fail F-96 — restore LiveSessionGuard::assertCanComplete before merge.
