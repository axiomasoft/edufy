<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Segments;

use Billing\Contracts\Segments\ActorSegment;
use Billing\Contracts\Segments\ActorSegmentRequest;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Contracts\Segments\InsufficientSegmentEvidenceException;
use Billing\Contracts\Segments\InsufficientTutorProofException;
use Billing\Contracts\Segments\ResolvedActorSegment;
use Billing\Contracts\Segments\ServiceContext;
use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Domain\Enums\LegalEntityKind;
use Billing\Domain\Enums\LegalEntityOwnerType;
use Billing\Domain\Enums\LegalEntityStatus;
use Billing\Domain\Models\LegalEntity;
use Billing\Infrastructure\Clients\Government\HttpGovernmentJurisdictionClient;
use Billing\Infrastructure\Clients\School\HttpSchoolBillingProfileClient;
use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;

final readonly class EdufyActorSegmentResolver implements ActorSegmentResolver
{
    /** @param Closure(string): WireClient $ownerClient */
    public function __construct(private VerifiedAuthorPort $verifiedAuthors, private Closure $ownerClient) {}

    public function resolve(ActorSegmentRequest $req): ResolvedActorSegment
    {
        if (DB::connection()->transactionLevel() > 0) {
            throw new CapabilityUnavailable('identity.principal.resolve', 'identity', 'wire.in_transaction');
        }
        $rows = $this->identity('principal.resolve', ['account_ids' => [$req->actorId]])['accounts'];
        $principal = $rows[0] ?? [];
        if (count($rows) !== 1 || $principal['account_id'] !== $req->actorId || $principal['canonical_id'] !== $req->actorId
            || ! $principal['exists'] || ! $principal['writable'] || $principal['status'] !== 'active') {
            throw new InsufficientSegmentEvidenceException('segment_evidence_incomplete');
        }
        $adult = $principal['age']['years'] !== null && $principal['age']['minor'] === false;

        return match ($req->serviceContext) {
            ServiceContext::TutorWorkspace => $this->tutor($req, $adult),
            ServiceContext::HomeHomework => $this->family($req, $adult),
            ServiceContext::SchoolLesson => $this->school($req),
            ServiceContext::PlatformAdmin, ServiceContext::PortalCommerce => $this->commerce($req),
        };
    }

    private function tutor(ActorSegmentRequest $req, bool $adult): ResolvedActorSegment
    {
        if (! $adult || ! $this->verifiedAuthors->isVerifiedAuthorForUser($req->actorId)
            || ! LegalEntity::activeOwner(LegalEntityOwnerType::Tutor, $req->actorId)->where('status', LegalEntityStatus::Verified->value)
                ->whereIn('entity_kind', [LegalEntityKind::SelfEmployedNpd->value, LegalEntityKind::Ip->value, LegalEntityKind::LlcPrivate->value])->exists()) {
            throw new InsufficientTutorProofException('segment_evidence_incomplete');
        }
        $tutor = new CanonicalRef(ActorSegment::PrivateTutor, $req->actorId);

        return $this->resolved($req, $tutor, $tutor->toBilliumAccountRef(), ['marketplace.verified_author', 'bil_legal_entities']);
    }

    private function family(ActorSegmentRequest $req, bool $adult): ResolvedActorSegment
    {
        $studentId = $req->studentId ?? $req->actorId;
        $isParent = $studentId !== $req->actorId;
        $payload = ['student_ids' => [$studentId]];
        if ($isParent) {
            $payload['parent_id'] = $req->actorId;
        }
        $links = $this->identity('guardianship.read', $payload)['links'];
        $subject = new CanonicalRef($isParent ? ActorSegment::Parent : ActorSegment::Student, $req->actorId);
        if (count($links) === 1 && $links[0]['student_id'] === $studentId
            && (! $isParent || $links[0]['parent_id'] === $req->actorId)) {
            $guardian = new CanonicalRef(ActorSegment::Parent, $links[0]['parent_id']);

            return $this->resolved($req, $subject, $guardian->toBilliumAccountRef(), ['identity.guardianship.read']);
        }
        if ($links === [] && ! $isParent && $adult) {
            return $this->resolved($req, $subject, 'acct:student:'.$req->actorId, ['identity.guardianship.read']);
        }

        throw new InsufficientSegmentEvidenceException('segment_evidence_incomplete');
    }

    private function commerce(ActorSegmentRequest $req): ResolvedActorSegment
    {
        $admin = $req->serviceContext === ServiceContext::PlatformAdmin;
        if ($admin) {
            $grant = $this->identity('global_grants.evaluate', ['actor_id' => $req->actorId, 'permission' => 'platform.administer']);
            if ($grant['allowed'] !== true) {
                throw new InsufficientSegmentEvidenceException('platform_grant_required');
            }
        }
        if ($req->schoolId !== null) {
            return $this->school($req, $admin);
        }
        if ($req->ministryId !== null || $req->regionId !== null || $req->networkId !== null) {
            throw new InsufficientSegmentEvidenceException('school_jurisdiction_evidence_required');
        }
        if ($admin) {
            $seller = new CanonicalRef(ActorSegment::PlatformSeller, 'installation');

            return $this->resolved($req, $seller, $seller->toBilliumAccountRef(), ['identity.global_grants.evaluate']);
        }

        $payload = ['parent_id' => $req->actorId];
        if ($req->studentId !== null) {
            $payload['student_ids'] = [$req->studentId];
        }
        $links = $this->identity('guardianship.read', $payload)['links'];
        foreach ($links as $link) {
            if ($link['parent_id'] === $req->actorId && ($req->studentId === null || $link['student_id'] === $req->studentId)) {
                $parent = new CanonicalRef(ActorSegment::Parent, $req->actorId);

                return $this->resolved($req, $parent, $parent->toBilliumAccountRef(), ['identity.guardianship.read']);
            }
        }

        throw new InsufficientSegmentEvidenceException('guardianship_required');
    }

    private function school(ActorSegmentRequest $req, bool $admin = false): ResolvedActorSegment
    {
        $id = $req->schoolId ?? throw new InsufficientSegmentEvidenceException('school_id_required');
        $school = new HttpSchoolBillingProfileClient(($this->ownerClient)('school'));
        $profile = $school->billingProfile($id);
        $kind = $profile['ownership_kind'];
        $mode = $profile['billing_mode'];
        $valid = match ($kind) {
            'private' => $mode === 'self_pay',
            'public_municipal', 'public_regional', 'public_federal' => in_array($mode, ['ministry_delegated', 'delegated_plus_topup'], true),
            'autonomous' => in_array($mode, ['self_pay', 'ministry_delegated', 'delegated_plus_topup'], true),
            default => false,
        };
        if (! $valid || $profile['school_id'] !== $id || ! $profile['is_active']
            || $profile['billing_classification_status'] !== 'classified' || $profile['billing_profile_revision'] < 1) {
            throw new InsufficientSegmentEvidenceException('classified_school_required');
        }

        $subject = new CanonicalRef($kind === 'private' ? ActorSegment::PrivateSchool : ActorSegment::PublicSchool, $id);
        $payer = $subject;
        $refs = array_filter(['schoolId' => $id, 'ministryId' => $profile['ministry_id'], 'regionId' => $profile['region_id'],
            'networkId' => $profile['network_id'], 'ownershipKind' => $kind, 'billingMode' => $mode]);
        $proof = ['school.billing_profile.read'];
        $lesson = $req->serviceContext === ServiceContext::SchoolLesson;
        $hierarchy = ! $lesson && ($req->regionId !== null || $req->networkId !== null || $req->ministryId !== null);
        if ($mode !== 'self_pay' || $hierarchy) {
            $government = new HttpGovernmentJurisdictionClient(($this->ownerClient)('government'));
            $authority = $government->authority($id);
            if ($authority !== $profile['ministry_id'] || ($authority === null && ($mode !== 'self_pay' || ! $admin))) {
                throw new InsufficientSegmentEvidenceException('school_jurisdiction_mismatch');
            }
            $proof[] = 'government.jurisdictions.read';
            if ($mode !== 'self_pay') {
                $payer = new CanonicalRef(ActorSegment::Ministry, $authority);
            }
        }
        if ($admin) {
            $proof[] = 'identity.global_grants.evaluate';
        }
        if ($hierarchy) {
            return $this->hierarchy($req, $school, $profile, $admin, $proof);
        }
        if ($admin) {
            return $this->resolved($req, $subject, $payer->toBilliumAccountRef(), $proof, $refs);
        }

        $context = $school->actorContext($id, $req->actorId, $req->serviceContext->value);
        $proof[] = 'school.actor_context.resolve';
        foreach ($context['memberships'] as $membership) {
            if ($context['actor_id'] !== $req->actorId || $membership['school_id'] !== $id) {
                continue;
            }
            if ($membership['staff']) {
                if ($lesson) {
                    $subject = new CanonicalRef(ActorSegment::SchoolTutor, $req->actorId);
                }

                return $this->resolved($req, $subject, $payer->toBilliumAccountRef(), $proof, $refs, $lesson ? $id : null);
            }
            if ($lesson && $membership['student']) {
                $students = $school->enrollment($id, $req->actorId)['students'];
                if (count($students) === 1 && $students[0]['student_id'] === $req->actorId && $students[0]['enrolled']) {
                    $proof[] = 'school.enrollment.verify';

                    return $this->resolved($req, new CanonicalRef(ActorSegment::Student, $req->actorId),
                        $payer->toBilliumAccountRef(), $proof, $refs, $id);
                }
            }
        }

        throw new InsufficientSegmentEvidenceException('school_membership_required');
    }

    private function hierarchy(ActorSegmentRequest $req, HttpSchoolBillingProfileClient $school, array $profile, bool $admin, array $proof): ResolvedActorSegment
    {
        $ministry = $profile['ministry_id'];
        if (($req->ministryId !== null && $req->ministryId !== $ministry)
            || ($req->regionId !== null && $req->regionId !== $profile['region_id'])
            || ($req->networkId !== null && $req->networkId !== $profile['network_id'])
            || ($req->regionId !== null && $req->networkId !== null)) {
            throw new InsufficientSegmentEvidenceException('hierarchy_mismatch');
        }
        if (! $admin) {
            $grants = config('commerce.wire.billing_profile_grants', []);
            $authorized = false;
            foreach ($grants[$req->actorId] ?? [] as $grant) {
                if ($grant['scope'] === 'ministry' && $grant['role'] === 'ministry_finance_officer' && $grant['id'] === $ministry) {
                    $authorized = true;
                    break;
                }
            }
            if (! $authorized) {
                throw new InsufficientSegmentEvidenceException('ministry_grant_required');
            }
            $proof[] = 'commerce.wire.billing_profile_grants';
        }
        $refs = array_filter(['ministryId' => $ministry, 'regionId' => $req->regionId, 'networkId' => $req->networkId]);
        if ($req->regionId !== null) {
            $structure = $school->structure($req->schoolId)['school'];
            if ($structure === null || ! $structure['is_active'] || $structure['id'] !== $req->schoolId || $structure['region_id'] !== $req->regionId) {
                throw new InsufficientSegmentEvidenceException('region_mismatch');
            }
            $proof[] = 'school.structure.read';
            $subject = new CanonicalRef(ActorSegment::Region, $req->regionId);
        } elseif ($req->networkId !== null) {
            $subject = new CanonicalRef(ActorSegment::SchoolNetwork, $req->networkId);
        } else {
            $subject = new CanonicalRef(ActorSegment::Ministry, $ministry);
        }
        $parent = $admin || $subject->segment === ActorSegment::Ministry ? null : $ministry;

        return $this->resolved($req, $subject, $subject->toBilliumAccountRef(), $proof, $refs, $parent);
    }

    private function identity(string $purpose, array $payload): array
    {
        $operation = 'identity.'.$purpose;
        if (DB::connection()->transactionLevel() > 0) {
            throw new CapabilityUnavailable($operation, 'identity', 'wire.in_transaction');
        }
        $reply = ($this->ownerClient)('identity')->call($operation, $payload, new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['owner' => 'identity', 'type' => 'platform', 'id' => null, 'purpose' => $purpose],
        ));
        if (! $reply->ok() || $reply->pending()) {
            throw new CapabilityUnavailable($operation, 'identity', $reply->details[0]['reason'] ?? 'wire.unavailable');
        }

        return $reply->data['result'];
    }

    private function resolved(ActorSegmentRequest $req, CanonicalRef $subject, string $payer, array $proof, array $refs = [], ?string $parent = null): ResolvedActorSegment
    {
        return new ResolvedActorSegment($subject, $payer, $subject->toTenantKey($parent),
            ['serviceContext' => $req->serviceContext->value] + $refs, $req->serviceContext, ['identity.principal.resolve', ...$proof]);
    }
}
