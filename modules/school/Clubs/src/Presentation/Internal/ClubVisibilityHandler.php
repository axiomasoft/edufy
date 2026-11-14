<?php

declare(strict_types=1);

namespace Clubs\Presentation\Internal;

use Clubs\Domain\Fsm\Policies\ClubVettingPolicy;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Infrastructure\Composition\SchoolAdmission;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.visibility.check for the exact object type Clubs\Domain\Models\ClubStaffVerification (object_id is the
 * verification id, account_id the canonical user id that ClubStaff.user_id carries). Files asks this on every
 * download, attach and replace, so every answer re-evaluates the current rights; the revision is the persisted
 * owner revision of the object and never a cache of the answer.
 *
 * Rights are those of the former in-process ClubVerificationAttachable and ClubVettingPolicy, selected by the scope
 * purpose Files forwards: view/download = applicant or reviewer, attach/replace = applicant only, publish and any
 * other purpose = denied. A school scope sees only that school's verification, the platform scope only platform
 * (school_id null) ones.
 */
final readonly class ClubVisibilityHandler
{
    public const string OBJECT_TYPE = ClubStaffVerification::class;

    private const string ADMISSION = 'school.files.verification_visibility';

    /** @var list<string> */
    private const array VIEW_PURPOSES = ['downloads.authorize', 'has_attachment.has_attachment', 'attachments.status'];

    /** @var list<string> */
    private const array ATTACH_PURPOSES = ['attach_file.attach', 'attachments.prepare', 'replace_attachments.replace'];

    public function __construct(private SchoolWireScope $scope) {}

    public function check(OperationRequest $request): HandlerResult
    {
        // Admission is decided before any lookup or SQL of this owner.
        try {
            SchoolAdmission::require(self::ADMISSION);
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'school.dependency_unavailable']]);
        }
        if (($request->payload['object_type'] ?? null) !== self::OBJECT_TYPE) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/object_type', 'reason' => 'school.visibility_object_type']]);
        }
        $verificationId = (string) $request->payload['object_id'];
        $actorId = (string) $request->payload['account_id'];
        $purpose = $request->scope['purpose'];
        $schoolId = $request->scope['type'] === 'school' ? $request->scope['id'] : null;

        return $this->scope->run($request, function () use ($verificationId, $actorId, $purpose, $schoolId): HandlerResult {
            // The tenant scope also exposes platform rows to a school; the predicate keeps the lookup on the trusted scope.
            $verification = ClubStaffVerification::query()->whereKey($verificationId)->where('school_id', $schoolId)->first();
            // The object school must equal the trusted scope exactly.
            if (! $verification instanceof ClubStaffVerification || $verification->school_id !== $schoolId) {
                throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/object_id', 'reason' => 'school.club_verification_not_visible']]);
            }
            $revision = $verification->revision;
            if (! is_int($revision) || $revision < 1) {
                throw new WireException(ErrorCode::Forbidden, [['pointer' => '/payload/object_id', 'reason' => 'school.club_verification_revision_unknown']]);
            }

            return new HandlerResult(['result' => ['visible' => $this->mayAccess($verification, $actorId, $purpose), 'revision' => $revision]]);
        });
    }

    private function mayAccess(ClubStaffVerification $verification, string $actorId, string $purpose): bool
    {
        $policy = app(ClubVettingPolicy::class);
        $subject = $verification->attributesToArray();
        if (in_array($purpose, self::ATTACH_PURPOSES, true)) {
            return $policy->applicant(actorId: $actorId, subject: $subject);
        }
        if (in_array($purpose, self::VIEW_PURPOSES, true)) {
            return $policy->applicant(actorId: $actorId, subject: $subject) || $policy->reviewer(actorId: $actorId, subject: $subject);
        }

        return false;
    }
}
