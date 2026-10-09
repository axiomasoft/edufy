<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktSubmission;
use Moderation\Domain\Models\Report;

/** Инв. 100: публикация только из approved-заявки, созданной последней подачей на модерацию. */
final readonly class ListingPublicationGuard
{
    /** @var list<string> */
    private const OPEN = [
        MktSubmissionStatus::Submitted->value,
        MktSubmissionStatus::Prescreen->value,
        MktSubmissionStatus::InReview->value,
        MktSubmissionStatus::ChangesRequested->value,
    ];

    /**
     * @param  array<string, mixed>  $listing
     */
    public function readyForModeration(array $listing): bool
    {
        $listingId = $listing['id'] ?? null;
        if (! is_string($listingId) || ! $this->listingIsComplete($listing) || ! $this->authorVerified($listing)) {
            return false;
        }

        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.listingpublicationguard.readyForModeration');
        return ! MktSubmission::query()->where('listing_id', $listingId)->whereIn('status', self::OPEN)->exists();
    }

    public function publicationAuthorized(string $listingId, ?string $approvingSubmissionId): bool
    {
        $latest = $this->latest($listingId);
        if ($latest === null) {
            return false;
        }
        if ($approvingSubmissionId !== null && $latest->id === $approvingSubmissionId) {
            return in_array($latest->status, [MktSubmissionStatus::InReview, MktSubmissionStatus::Approved], true);
        }

        return $latest->status === MktSubmissionStatus::Approved;
    }

    public function canReturnToDraft(string $listingId, ?string $closingSubmissionId): bool
    {
        $latest = $this->latest($listingId);
        if ($latest === null) {
            return false;
        }
        if ($closingSubmissionId !== null && $latest->id === $closingSubmissionId) {
            return true;
        }

        return in_array($latest->status, [MktSubmissionStatus::Rejected, MktSubmissionStatus::Withdrawn], true);
    }

    public function hasOpenReport(string $listingId): bool
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.listingpublicationguard.hasOpenReport');
        return Report::query()
            ->where('reportable_type', 'mkt_listings')
            ->where('reportable_id', $listingId)
            ->whereIn('status', ['open', 'in_review'])
            ->exists();
    }

    public function hasConfirmedViolation(string $listingId): bool
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.listingpublicationguard.hasConfirmedViolation');
        return Report::query()
            ->where('reportable_type', 'mkt_listings')
            ->where('reportable_id', $listingId)
            ->where('status', 'in_review')
            ->exists()
            || Report::query()
                ->where('reportable_type', 'mkt_listings')
                ->where('reportable_id', $listingId)
                ->where('status', 'resolved')
                ->whereNotNull('resolution')
                ->where('resolution', '!=', 'none')
                ->exists();
    }

    /**
     * @param  array<string, mixed>  $listing
     */
    private function listingIsComplete(array $listing): bool
    {
        if (! is_string($listing['kind'] ?? null) || $listing['kind'] === '' || $listing['price'] === null) {
            return false;
        }
        if (! isset($listing['age_from'], $listing['age_to'])) {
            return false;
        }
        $courseId = $listing['course_id'] ?? null;
        if (! is_string($courseId) || ! Schema::hasTable('crs_courses')) {
            return true;
        }
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.listingpublicationguard.listingIsComplete');
        if (! DB::table('crs_courses')->where('id', $courseId)->exists()) {
            return true;
        }
        $steps = Schema::hasTable('crs_steps') ? 'crs_steps' : null;
        if ($steps === null) {
            return true;
        }

        return DB::table($steps)->where('course_id', $courseId)->exists();
    }

    /**
     * @param  array<string, mixed>  $listing
     */
    private function authorVerified(array $listing): bool
    {
        $profileId = $listing['author_profile_id'] ?? null;
        if (! is_string($profileId)) {
            return false;
        }

        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.listingpublicationguard.authorVerified');
        $status = MktAuthorProfile::query()->whereKey($profileId)->value('status');
        $raw = $status instanceof MktAuthorStatus ? $status->value : $status;

        return $raw === MktAuthorStatus::Verified->value;
    }

    private function latest(string $listingId): ?MktSubmission
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.listingpublicationguard.latest');
        return MktSubmission::query()
            ->where('listing_id', $listingId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }
}
