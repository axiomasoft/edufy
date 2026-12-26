<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Vetting;

use Clubs\Contracts\ClubVettingAudienceReader;
use Clubs\Domain\Enums\ClubStaffVerificationStatus;
use Clubs\Domain\Fsm\Policies\ClubVettingPolicy;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Infrastructure\Composition\SchoolAdmission;
use LogicException;

final readonly class ClubVettingAudienceReaderImpl implements ClubVettingAudienceReader
{
    public function __construct(private ClubVettingPolicy|\Closure|null $policy = null) {}

    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array
    {
        $kinds = [
            ClubStaffVerificationStatus::Approved->value => ['approved'],
            ClubStaffVerificationStatus::Rejected->value => ['rejected', 'revoked'],
            ClubStaffVerificationStatus::Withdrawn->value => ['withdrawn'],
        ];
        $openStatuses = [
            ClubStaffVerificationStatus::Submitted->value,
            ClubStaffVerificationStatus::Prescreen->value,
            ClubStaffVerificationStatus::PrescreenHold->value,
            ClubStaffVerificationStatus::InReview->value,
            ClubStaffVerificationStatus::ChangesRequested->value,
        ];
        if (isset($kinds[$status]) ? ! in_array($resolutionKind, $kinds[$status], true)
            : ! in_array($status, $openStatuses, true) || $resolutionKind !== null) {
            throw new LogicException('Некорректная пара status/resolution_kind допуска секции.');
        }
        $reviewNotifyStatuses = [
            ClubStaffVerificationStatus::Submitted->value,
            ClubStaffVerificationStatus::InReview->value,
            ClubStaffVerificationStatus::Approved->value,
        ];
        if (in_array($status, $reviewNotifyStatuses, true) || $resolutionKind === 'revoked') {
            SchoolAdmission::require('school.vetting.review_authority');
        }
        // Status is the immutable event snapshot: current status may already have advanced.
        $verification = ClubStaffVerification::query()->with('clubStaff')->findOrFail($verificationId);
        $staff = $verification->clubStaff;
        if ($staff === null || $staff->school_id !== $verification->school_id) {
            throw new LogicException('Некорректный owner/tenant заявки.');
        }
        $ids = [$staff->user_id];
        if (in_array($status, [ClubStaffVerificationStatus::Submitted->value, ClubStaffVerificationStatus::InReview->value], true)
            || $resolutionKind === 'revoked'
            || ($status === ClubStaffVerificationStatus::Approved->value && $staff->school_id !== null)) {
            $ids = [...$ids, ...SchoolAdmission::resolve($this->policy, ClubVettingPolicy::class)->reviewerIds(schoolId: $staff->school_id)];
        }

        return array_values(array_unique($ids));
    }
}
