<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Social\Contracts\Qualification\SocialConformanceDecision;
use Social\Contracts\Qualification\SocialPrivacyCascadePort;
use Social\Contracts\Qualification\SocKitFoundationQualificationPort;
use Social\Contracts\SocialPostRef;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Support\Data\ActorRef;

final readonly class SocKitQualification implements SocialPrivacyCascadePort, SocKitFoundationQualificationPort
{
    public function __construct(private TenantContext $tenant) {}

    public function qualifyPostPrescreenAndPublish(string $schoolId, string $authorId, string $postRef, string $surfaceKind,
        string $visibilityScope, string $prescreenVerdict, bool $aiAvailable = true, bool $commerceAvailable = true): SocialConformanceDecision
    {
        $row = $this->post($schoolId, $postRef);
        $expected = match ($prescreenVerdict) {
            'approved' => 'published', 'held' => 'held', 'rejected' => 'rejected', default => null,
        };
        $audience = AudienceSpec::fromWire(json_decode($row->audience, true, flags: JSON_THROW_ON_ERROR));
        $matches = $row->author_ref === (new ActorRef('account', $authorId))->toWire()
            && ($row->surface_kind === $surfaceKind || (EdufySurfaceKindMap::TO_PRIVACY_FLOOR[$row->surface_kind] ?? null) === $surfaceKind)
            && $expected === $row->publication_state && $row->visibility === 'visible' && $row->content_state === 'retained'
            && $audience->scope?->value === $visibilityScope;

        return $this->decision($schoolId, $row, $matches, $matches ? 'stored_verdict_matches' : 'post_evidence_mismatch');
    }

    public function qualifySocialReportAndRealtimeGate(string $schoolId, string $reporterId, string $postRef, string $reason,
        bool $aiAvailable = true, bool $commerceAvailable = true): SocialConformanceDecision
    {
        $row = $this->post($schoolId, $postRef);

        return $this->decision($schoolId, $row, false, 'report_and_realtime_evidence_required');
    }

    public function verifyFoundationP55Predicates(string $schoolId, string $postRef, string $actorAgeBand,
        bool $guardianConsentGranted, string $floorScope): SocialConformanceDecision
    {
        $row = $this->post($schoolId, $postRef);
        $audience = AudienceSpec::fromWire(json_decode($row->audience, true, flags: JSON_THROW_ON_ERROR));
        $matches = match ($floorScope) {
            'private_class' => $audience->contourLevel === 'class',
            'school_only' => $audience->contourLevel === 'school' && $audience->contour?->value === $schoolId,
            'public_forbidden' => in_array($audience->scope?->value, ['direct', 'group', 'contour'], true),
            'public' => $audience->scope?->value === 'public',
            default => false,
        };
        $allowed = $matches && ($actorAgeBand === 'adult' || ($guardianConsentGranted && ! in_array($audience->scope?->value, ['platform', 'public'], true)));

        return $this->decision($schoolId, $row, $allowed, $allowed ? 'floor_satisfied' : 'floor_denied');
    }

    public function cascadePrivacyOrModerationRevoke(string $schoolId, string $subjectId, string $postRef,
        string $cascadeTrigger, int $sourceRevision, bool $underRetentionHold = false): SocialConformanceDecision
    {
        $row = $this->post($schoolId, $postRef);
        if ($row->author_ref !== (new ActorRef('account', $subjectId))->toWire() || (int) $row->revision !== $sourceRevision) {
            return $this->decision($schoolId, $row, false, 'cascade_subject_or_revision_mismatch');
        }
        if ($row->visibility === 'visible') {
            app(SocKitSocialDriver::class)->hideAtRevision(new SocialPostRef($postRef), $sourceRevision);
        }
        $row = $this->post($schoolId, $postRef);
        $completed = $row->visibility !== 'visible' && ($cascadeTrigger !== 'erasure_requested' || $underRetentionHold || $row->content_state === 'erased');

        return $this->decision($schoolId, $row, $completed, $completed ? 'visibility_withdrawn' : 'erasure_pending', $completed);
    }

    private function post(string $school, string $ref): object
    {
        if (! Str::isUuid($ref)) {
            throw new CapabilityUnavailable('community.social.sockit_foundation_qualification', 'community', 'native_post_required');
        }
        $this->tenant->assertKey(new TenantKey('school', $school));

        return DB::connection('community')->table('soc_posts')->where(['installation' => $school, 'panel' => 'edufy.social',
            'host_type' => 'school', 'host_key' => $school, 'id' => $ref])->firstOrFail();
    }

    private function decision(string $school, object $row, bool $conforms, string $status, bool $cascade = false): SocialConformanceDecision
    {
        return new SocialConformanceDecision($conforms, $status, $school, $row->id, $row->publication_state,
            realtimeDelivered: false, privacyFloorApplied: $conforms, cascadeCompleted: $cascade,
            aiDegradedResilient: false, commerceDegradedResilient: false, sourceRevision: (int) $row->revision, witnessKind: 'sockit.post_revision');
    }
}
