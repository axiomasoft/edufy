<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Vetting;

use Clubs\Infrastructure\Composition\AcademyAdmission;
use Clubs\Contracts\ClubVettingAudienceReader;
use Clubs\Domain\Fsm\Policies\ClubVettingPolicy;
use Clubs\Domain\Models\ClubStaffVerification;
use LogicException;

final readonly class ClubVettingAudienceReaderImpl implements ClubVettingAudienceReader
{
    public function __construct(private ClubVettingPolicy|\Closure|null $policy = null) {}

    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array
    {
        $kinds = ['approved' => ['approved'], 'rejected' => ['rejected', 'revoked'], 'withdrawn' => ['withdrawn']];
        if (isset($kinds[$status]) ? ! in_array($resolutionKind, $kinds[$status], true)
            : ! in_array($status, ['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested'], true) || $resolutionKind !== null) {
            throw new LogicException('Некорректная пара status/resolution_kind допуска секции.');
        }
        if (in_array($status, ['submitted', 'in_review', 'approved'], true) || $resolutionKind === 'revoked') {
            AcademyAdmission::require('academy.vetting.review_authority');
        }
        // Status is the immutable event snapshot: current status may already have advanced.
        $verification = ClubStaffVerification::query()->with('clubStaff')->findOrFail($verificationId);
        $staff = $verification->clubStaff;
        if ($staff === null || $staff->school_id !== $verification->school_id) {
            throw new LogicException('Некорректный owner/tenant заявки.');
        }
        $ids = [$staff->user_id];
        if (in_array($status, ['submitted', 'in_review'], true) || $resolutionKind === 'revoked'
            || $status === 'approved' && $staff->school_id !== null) {
            $ids = [...$ids, ...AcademyAdmission::resolve($this->policy, ClubVettingPolicy::class)->reviewerIds(schoolId: $staff->school_id)];
        }

        return array_values(array_unique($ids));
    }
}
