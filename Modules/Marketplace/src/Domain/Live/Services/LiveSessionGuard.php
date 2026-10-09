<?php

declare(strict_types=1);

namespace Marketplace\Domain\Live\Services;

use Identity\Contracts\StudentAgeReader;
use LogicException;
use Marketplace\Contracts\AuthorStanding;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Services\LivePurchaseConsentGate;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;

final readonly class LiveSessionGuard
{
    public function __construct(
        private AuthorStanding|false|null $standing = null,
        private ActiveTeachingSanctionLookup|false|null $sanctions = null,
        private StudentAgeReader|false|null $ages = null,
        private LiveParticipantResolver|false|null $participants = null,
        private LivePurchaseConsentGate|false|null $consent = null,
    ) {}

    public function assertCanStart(MktLiveSession $session): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.live.services.livesessionguard.assertCanStart');
        if (! \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->standing, \Marketplace\Contracts\AuthorStanding::class)->isVerified(authorProfileId: $session->author_profile_id)) {
            throw new LogicException('Author profile is not verified.');
        }

        $authorUserId = MktAuthorProfile::query()->whereKey($session->author_profile_id)->value('user_id');
        if (! is_string($authorUserId) || \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->sanctions, \Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup::class)->hasBlockingSanction(userId: $authorUserId)) {
            throw new LogicException('Author has an active teaching sanction.');
        }

        $studentIds = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->participants, \Marketplace\Domain\Live\Services\LiveParticipantResolver::class)->studentIdsForListing(listingId: $session->listing_id);
        foreach ($studentIds as $studentId) {
            if (\Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->consent, \Marketplace\Domain\Market\Services\LivePurchaseConsentGate::class)->allows(listingKind: 'live', listingId: $session->listing_id, studentId: $studentId) === false) {
                throw new LogicException('Live participation consent is missing for a participant.');
            }
        }

        $this->assertRecordingRequiredIsValid(
            session: $session,
            recordingRequired: (bool) $session->recording_required,
        );
    }

    public function assertRecordingRequiredIsValid(MktLiveSession $session, bool $recordingRequired): void
    {
        if ($recordingRequired) {
            return;
        }

        if ($this->requiresRecording(listingId: $session->listing_id)) {
            throw new LogicException('Recording cannot be disabled while a minor participates.');
        }
    }

    public function requiresRecording(string $listingId): bool
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.live.services.livesessionguard.requiresRecording');
        foreach (\Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->participants, \Marketplace\Domain\Live\Services\LiveParticipantResolver::class)->studentIdsForListing(listingId: $listingId) as $studentId) {
            if (\Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->ages, \Identity\Contracts\StudentAgeReader::class)->isMinor(studentId: $studentId) === true) {
                return true;
            }
        }

        return false;
    }

    public function assertCanComplete(MktLiveSession $session): void
    {
        if (! $session->recording_required) {
            return;
        }

        if ($session->recording_file_id === null || $session->recording_file_id === '') {
            throw new LogicException('Completed live session requires a recording file.');
        }
    }
}
