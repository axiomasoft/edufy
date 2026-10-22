<?php

declare(strict_types=1);

namespace Clubs\Presentation\Internal;

use Clubs\Contracts\ClubVettingAudienceReader;
use Clubs\Domain\Models\ClubStaffVerification;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;

/**
 * The club_vetting_recipients selector of school.audience.resolve (operation owned by Contingent, selector owned here).
 * The verification must belong exactly to the trusted scope (a school scope sees only that school's verification, the
 * platform scope only platform ones) before the owner reader names any recipient; the reader keeps its own guards, so an
 * unavailable review authority stays unavailable and is never answered with an empty audience.
 */
final readonly class ClubVettingAudienceContribution
{
    public const string SELECTOR = 'club_vetting_recipients';

    public function __construct(private ClubVettingAudienceReader $recipients) {}

    /** @return list<string> */
    public function resolve(OperationRequest $request, ?string $schoolId): array
    {
        $input = $request->payload['club_vetting'] ?? null;
        $verificationId = is_array($input) ? ($input['verification_id'] ?? null) : null;
        $status = is_array($input) ? ($input['status'] ?? null) : null;
        $kind = is_array($input) ? ($input['resolution_kind'] ?? null) : null;
        if (! is_string($verificationId) || ! Str::isUuid($verificationId) || ! is_string($status) || $status === '' || ($kind !== null && ! is_string($kind))) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/club_vetting', 'reason' => 'school.audience_club_vetting_required']]);
        }
        // The tenant scope also exposes platform rows to a school; the object school must equal the trusted scope exactly.
        $verification = ClubStaffVerification::query()->whereKey($verificationId)->first();
        if (! $verification instanceof ClubStaffVerification || $verification->school_id !== $schoolId) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/club_vetting/verification_id', 'reason' => 'school.club_verification_not_visible']]);
        }

        return array_values($this->recipients->recipientIds($verificationId, $status, $kind));
    }
}
