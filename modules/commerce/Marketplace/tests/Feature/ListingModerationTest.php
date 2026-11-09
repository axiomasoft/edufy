<?php

declare(strict_types=1);

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Application\Ports\Learning\CourseReader;
use Marketplace\Application\Ports\Moderation\ListingReportStatus;
use Marketplace\Application\Ports\Moderation\PrescreenPort;
use Marketplace\Domain\Market\Actions\ApproveSubmission;
use Marketplace\Domain\Market\Actions\RelistListing;
use Marketplace\Domain\Market\Actions\RemoveListing;
use Marketplace\Domain\Market\Actions\SendListingToModeration;
use Marketplace\Domain\Market\Actions\SubmitAuthorForVerification;
use Marketplace\Domain\Market\Actions\VerifyAuthor;
use Marketplace\Domain\Market\Actions\WithdrawListing;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\MarketPrescreenRunner;
use Marketplace\Infrastructure\Unavailable\LearningCourseReader;

require_once __DIR__.'/market-helpers.php';

uses(RefreshDatabase::class);

it('(а) publishes only after prescreen and a human approval', function (): void {
    [$author, $moderator, $profile, $listing] = marketActors();
    bindMarketModerator($moderator->id);
    app()->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public int $calls = 0;

        public array $transactionLevels = [];

        public function start(array $verification): array
        {
            $this->calls++;
            $this->transactionLevels[] = DB::transactionLevel();

            return ['verdict' => 'allow', 'request_id' => (string) Str::uuid7()];
        }
    });

    $transactionLevel = DB::transactionLevel();
    $result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $moderator, $profile, $listing): array {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);
        app(VerifyAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id);
        app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id);
        $submissionId = (string) $listing->submissions()->value('id');
        expect(app(MarketPrescreenRunner::class)->run(submissionId: $submissionId))->toBe('in_review');
        expect(app(MarketPrescreenRunner::class)->run(submissionId: $submissionId))->toBe('in_review');
        app(ApproveSubmission::class)->handle(submissionId: $submissionId, actorId: $moderator->id);

        return [
            'submission' => MktSubmission::query()->where('listing_id', $listing->id)->firstOrFail(),
            'listing' => $listing->refresh(),
            'published' => DB::table('carrier_outbox')->where('name', 'marketplace.listing.published')->exists(),
        ];
    });

    expect($result['submission']->status)->toBe(MktSubmissionStatus::Approved)
        ->and($result['submission']->prescreen_verdict)->toBe('allow')
        ->and($result['listing']->status)->toBe(MktListingStatus::Published)
        ->and($result['listing']->published_at)->not->toBeNull()
        ->and($result['published'])->toBeTrue()
        ->and(app(PrescreenPort::class)->calls)->toBe(1)
        ->and(app(PrescreenPort::class)->transactionLevels)->toBe([$transactionLevel]);
});

it('(б) refuses publish without an approved submission', function (): void {
    [$author, $moderator, $profile, $listing] = marketActors();
    bindMarketModerator($moderator->id);
    app()->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public function start(array $verification): array
        {
            return ['verdict' => 'allow'];
        }
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $moderator, $profile, $listing): void {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);
        app(VerifyAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id);
        app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id);
        app(MarketPrescreenRunner::class)->run(submissionId: (string) $listing->submissions()->value('id'));

        expect(fn () => app(StateMachinePort::class)->fire(
            edge: 'course.publish',
            subjectType: 'mkt_listing',
            subjectId: $listing->id,
            actorId: null,
        ))->toThrow(LogicException::class);
    });

    expect($listing->refresh()->status)->toBe(MktListingStatus::Pending);
});

it('resumes prescreen after its named transition committed without owner IO', function (): void {
    [$author, $moderator, $profile, $listing] = marketActors();
    bindMarketModerator($moderator->id);
    app()->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public array $requests = [];

        public function start(array $verification): array
        {
            $this->requests[] = $verification;

            return ['verdict' => 'allow'];
        }
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $moderator, $profile, $listing): void {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);
        app(VerifyAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id);
        app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id);
        $submissionId = (string) $listing->submissions()->value('id');
        app(StateMachinePort::class)->fire(edge: 'course.start_prescreen', subjectType: 'mkt_submission', subjectId: $submissionId, actorId: null);
        expect(app(PrescreenPort::class)->requests)->toBe([])
            ->and(MktSubmission::query()->findOrFail($submissionId)->status)->toBe(MktSubmissionStatus::Prescreen);

        expect(app(MarketPrescreenRunner::class)->run(submissionId: $submissionId))->toBe('in_review')
            ->and(app(MarketPrescreenRunner::class)->run(submissionId: $submissionId))->toBe('in_review')
            ->and(app(PrescreenPort::class)->requests)->toBe([[
                'id' => $submissionId, 'listing_id' => $listing->id, 'subject_type' => 'mkt_submissions',
            ]]);
    });
    expect($listing->refresh()->status)->toBe(MktListingStatus::Pending);
});

it('(г) keeps a hard block and a missing provider in the human queue', function (): void {
    [$author, $moderator, $profile, $listing] = marketActors();
    bindMarketModerator($moderator->id);
    $blocked = MktListing::factory()->create([
        'author_profile_id' => $profile->id,
        'price' => '900.00',
        'kind' => 'recorded',
        'age_from' => 11,
        'age_to' => 16,
        'status' => MktListingStatus::Draft->value,
    ]);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $moderator, $profile, $listing, $blocked): void {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);
        app(VerifyAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id);
        app()->instance(PrescreenPort::class, new class implements PrescreenPort
        {
            public function start(array $verification): array
            {
                return ['verdict' => 'reject', 'reasons' => ['hard_block']];
            }
        });
        app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id);
        $hardId = (string) $listing->submissions()->value('id');
        app(MarketPrescreenRunner::class)->run(submissionId: $hardId);

        app()->forgetInstance(MarketPrescreenRunner::class);
        app()->instance(PrescreenPort::class, new class implements PrescreenPort
        {
            public function start(array $verification): array
            {
                return ['verdict' => 'hold', 'unconfigured' => true];
            }
        });
        app(SendListingToModeration::class)->handle(listingId: $blocked->id, actorId: $author->id);
        $heldId = (string) $blocked->submissions()->value('id');
        app(MarketPrescreenRunner::class)->run(submissionId: $heldId);
    });

    $hard = MktSubmission::query()->where('listing_id', $listing->id)->firstOrFail();
    $held = MktSubmission::query()->where('listing_id', $blocked->id)->firstOrFail();
    expect($hard->status)->toBe(MktSubmissionStatus::InReview)
        ->and($hard->prescreen_verdict)->toBe('hard_block')
        ->and($listing->refresh()->status)->toBe(MktListingStatus::Pending)
        ->and($held->status)->toBe(MktSubmissionStatus::InReview)
        ->and($held->prescreen_verdict)->toBe('held_without_case')
        ->and($held->ai_task_id)->toBeNull()
        ->and($blocked->refresh()->status)->toBe(MktListingStatus::Pending);
});

it('(д) requires a new submission to relist and returns a withdrawn submission to draft', function (): void {
    [$author, $moderator, $profile, $listing] = publishedMarketListing();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $listing): void {
        app(WithdrawListing::class)->handle(listingId: $listing->id, actorId: $author->id);
        app(RelistListing::class)->handle(listingId: $listing->id, actorId: $author->id);
    });

    expect($listing->refresh()->status)->toBe(MktListingStatus::Pending)
        ->and(MktSubmission::query()->where('listing_id', $listing->id)->count())->toBe(2);

    $draft = MktListing::factory()->create([
        'author_profile_id' => $profile->id,
        'price' => '700.00',
        'kind' => 'live',
        'age_from' => 12,
        'age_to' => 17,
        'status' => MktListingStatus::Draft->value,
    ]);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $draft): void {
        app(SendListingToModeration::class)->handle(listingId: $draft->id, actorId: $author->id);
        $submissionId = (string) $draft->submissions()->value('id');
        app(SendListingToModeration::class)->withdraw(submissionId: $submissionId, actorId: $author->id);
    });

    expect($draft->refresh()->status)->toBe(MktListingStatus::Draft)
        ->and($draft->submissions()->firstOrFail()->status)->toBe(MktSubmissionStatus::Withdrawn);
});

it('(ж) hides and removes a listing only from the complaint contour', function (): void {
    [$author, $moderator, $profile, $listing] = publishedMarketListing();
    $reports = marketBindReportStatus(null);

    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(RemoveListing::class)->hide(listingId: $listing->id, actorId: $moderator->id),
    ))->toThrow(LogicException::class);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($moderator, $listing, $reports): void {
        // the complaint lives in moderation (another service); Marketplace asks its ListingReportStatus port.
        $reports->reported = $listing->id;
        $reports->confirmed = $listing->id;
        app(RemoveListing::class)->hide(listingId: $listing->id, actorId: $moderator->id);
        app(RemoveListing::class)->handle(listingId: $listing->id, actorId: $moderator->id);
    });

    expect($listing->refresh()->status)->toBe(MktListingStatus::Removed);
});

it('keeps a course listing out of moderation while learning has no course capability', function (): void {
    [$author, $moderator, $profile, $listing] = marketActors();
    bindMarketModerator($moderator->id);
    app()->forgetInstance(CourseReader::class);
    expect(app(CourseReader::class))->toBeInstanceOf(LearningCourseReader::class);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $moderator, $profile, $listing): void {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);
        app(VerifyAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id);
        expect(fn () => app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id))->toThrow(Exception::class);
    });

    expect($listing->fresh()->status)->toBe(MktListingStatus::Draft)
        ->and(MktSubmission::query()->where('listing_id', $listing->id)->exists())->toBeFalse();
});

/** Moderation owner double: the listing with an open complaint (null = none). */
function marketBindReportStatus(?string $reportedListingId): ListingReportStatus
{
    return app()->instance(ListingReportStatus::class, new class($reportedListingId) implements ListingReportStatus
    {
        public function __construct(public ?string $reported) {}

        public function hasOpenReport(string $listingId): bool
        {
            return $listingId === $this->reported;
        }

        public function hasConfirmedViolation(string $listingId): bool
        {
            return $listingId === $this->confirmed;
        }

        public ?string $confirmed = null;
    });
}
