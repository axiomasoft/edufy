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
        private AuthorStanding $standing,
        private ActiveTeachingSanctionLookup $sanctions,
        private StudentAgeReader $ages,
        private LiveParticipantResolver $participants,
        private LivePurchaseConsentGate $consent,
    ) {}

    public function assertCanStart(MktLiveSession $session): void
    {
        if (! $this->standing->isVerified(authorProfileId: $session->author_profile_id)) {
            throw new LogicException('Author profile is not verified.');
        }

        $authorUserId = MktAuthorProfile::query()->whereKey($session->author_profile_id)->value('user_id');
        if (! is_string($authorUserId) || $this->sanctions->hasBlockingSanction(userId: $authorUserId)) {
            throw new LogicException('Author has an active teaching sanction.');
        }

        $studentIds = $this->participants->studentIdsForListing(listingId: $session->listing_id);
        foreach ($studentIds as $studentId) {
            if ($this->consent->allows(listingKind: 'live', listingId: $session->listing_id, studentId: $studentId) === false) {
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
        foreach ($this->participants->studentIdsForListing(listingId: $listingId) as $studentId) {
            if ($this->ages->isMinor(studentId: $studentId) === true) {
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
