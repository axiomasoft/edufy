<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ReportAuthorityPort;
use SchoolOrg\Contracts\ReportPolicyPort;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AttendanceReportAudit;
use SchoolOrg\Domain\Models\AttendanceReportDocument;
use SchoolOrg\Domain\Models\AttendanceReportSubjectMap;
use SchoolOrg\Domain\Models\AttendanceReportVersion;
use SchoolOrg\Domain\Models\ReportAssignment;
use SchoolOrg\Domain\Models\ReportCommandOutcome;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class AttendanceReportGovernanceService
{
    private const array REQUIRED_POLICY_KEYS = [
        'processing_basis_ref',
        'retention_policy_revision',
        'subject_map_revision',
        'hold_policy_ref',
        'preview_policy_revision',
    ];

    public function __construct(
        private TenantContext $tenant,
        private ReportAuthorityPort $authority,
        private ReportPolicyPort $policies,
        private AttendanceRosterReadAdmission $rosterAdmission,
        private AttendanceGroupMembershipReadAdmission $membershipAdmission,
        private AttendanceSessionReadAdmission $sessionAdmission,
    ) {}

    /**
     * @param  array<string, mixed>  $objectScope
     * @param  array<string, mixed>  $credentialEnvelope
     * @return array<string, mixed>
     */
    public function admitAction(
        string $actorId,
        string $schoolId,
        string $action,
        array $objectScope,
        array $credentialEnvelope = [],
    ): array {
        $this->assertOutsideTransaction('report_authority_check_inside_transaction_forbidden');

        if (($credentialEnvelope['allow'] ?? null) !== null || ($credentialEnvelope['permissions'] ?? null) !== null) {
            throw new InvalidAttendanceReport('body_supplied_authority_flags_forbidden');
        }
        if (($credentialEnvelope['audience'] ?? 'school') !== 'school') {
            throw new InvalidAttendanceReport('invalid_credential_audience');
        }
        if (($credentialEnvelope['acting_as'] ?? 'self') !== 'self' || ! empty($credentialEnvelope['delegated_by'])) {
            throw new InvalidAttendanceReport('delegated_or_substituted_actor_forbidden');
        }

        $decision = $this->authority->authorizePrincipalAndAction(
            actorId: $actorId,
            schoolId: $schoolId,
            action: $action,
            objectScope: $objectScope,
            credentialEnvelope: $credentialEnvelope,
        );

        if (! ($decision['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($decision['reason'] ?? 'report_action_forbidden'));
        }

        return $decision;
    }

    public function assertIndependentSourceAdmission(string $sourceKind, string $actorId, ClassTermContext $context): void
    {
        $this->assertOutsideTransaction('source_admission_inside_transaction_forbidden');
        match ($sourceKind) {
            'roster' => $this->rosterAdmission->assertCurrent($actorId, $context),
            'group_membership' => $this->membershipAdmission->assertCurrent($actorId, $context),
            'session' => $this->sessionAdmission->assertCurrent($actorId, $context),
            default => throw new InvalidAttendanceReport('unknown_source_admission_kind'),
        };
    }

    /**
     * @param  list<string>  $allowedActions
     */
    public function assignRole(
        string $adminActorId,
        string $schoolId,
        string $classId,
        string $academicYearId,
        string $termId,
        string $targetActorId,
        string $role,
        array $allowedActions,
        ?string $documentId = null,
    ): ReportAssignment {
        $this->admitAction($adminActorId, $schoolId, 'assign', [
            'class_id' => $classId,
            'academic_year_id' => $academicYearId,
            'term_id' => $termId,
            'document_id' => $documentId,
        ]);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $adminActorId,
            $schoolId,
            $classId,
            $academicYearId,
            $termId,
            $targetActorId,
            $role,
            $allowedActions,
            $documentId,
        ): ReportAssignment {
            return DB::transaction(function () use (
                $adminActorId,
                $schoolId,
                $classId,
                $academicYearId,
                $termId,
                $targetActorId,
                $role,
                $allowedActions,
                $documentId,
            ): ReportAssignment {
                $latestRev = (int) ReportAssignment::query()
                    ->where('class_id', $classId)
                    ->where('academic_year_id', $academicYearId)
                    ->where('term_id', $termId)
                    ->max('assignment_revision');
                $nextRev = $latestRev + 1;

                $assignment = ReportAssignment::query()->create([
                    'school_id' => $schoolId,
                    'class_id' => $classId,
                    'academic_year_id' => $academicYearId,
                    'term_id' => $termId,
                    'document_id' => $documentId,
                    'actor_id' => $targetActorId,
                    'role' => $role,
                    'allowed_actions' => array_values(array_unique($allowedActions)),
                    'assignment_revision' => $nextRev,
                    'assigned_by' => $adminActorId,
                ]);

                $doc = AttendanceReportDocument::query()
                    ->where('class_id', $classId)
                    ->where('academic_year_id', $academicYearId)
                    ->where('term_id', $termId)
                    ->first();
                if ($doc !== null) {
                    $doc->assignment_revision = $nextRev;
                    $doc->save();
                }

                return $assignment;
            });
        });
    }

    public function revokeAssignment(string $adminActorId, string $schoolId, string $assignmentId): ReportAssignment
    {
        $this->admitAction($adminActorId, $schoolId, 'assign', ['assignment_id' => $assignmentId]);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($assignmentId): ReportAssignment {
            return DB::transaction(function () use ($assignmentId): ReportAssignment {
                /** @var ReportAssignment $assignment */
                $assignment = ReportAssignment::query()->findOrFail($assignmentId);
                $nextRev = ((int) ReportAssignment::query()
                    ->where('class_id', $assignment->class_id)
                    ->where('academic_year_id', $assignment->academic_year_id)
                    ->where('term_id', $assignment->term_id)
                    ->max('assignment_revision')) + 1;

                $assignment->revoked_at = CarbonImmutable::now();
                $assignment->assignment_revision = $nextRev;
                $assignment->save();

                $doc = AttendanceReportDocument::query()
                    ->where('class_id', $assignment->class_id)
                    ->where('academic_year_id', $assignment->academic_year_id)
                    ->where('term_id', $assignment->term_id)
                    ->first();
                if ($doc !== null) {
                    $doc->assignment_revision = $nextRev;
                    $doc->save();
                    $version = AttendanceReportVersion::query()
                        ->where('document_id', $doc->id)
                        ->where('revision', $doc->current_revision)
                        ->first();
                    if ($version !== null && $version->state !== 'approved') {
                        $version->preview_binding = null;
                        $version->save();
                    }
                }

                return $assignment;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $documentPayload
     * @param  array<string, mixed>  $policyInputs
     * @param  list<string>  $subjectUserIds
     * @param  array<string, mixed>  $credentialEnvelope
     */
    public function saveDraftVersion(
        string $callerService,
        string $operationId,
        string $actorId,
        string $schoolId,
        string $classId,
        string $academicYearId,
        string $termId,
        ?int $expectedRevision,
        array $documentPayload,
        array $policyInputs,
        array $subjectUserIds,
        array $credentialEnvelope = [],
    ): AttendanceReportVersion {
        $action = ($expectedRevision === null || $expectedRevision === 0) ? 'create' : 'edit';
        $auth = $this->admitAction($actorId, $schoolId, $action, [
            'class_id' => $classId,
            'academic_year_id' => $academicYearId,
            'term_id' => $termId,
        ], $credentialEnvelope);

        $this->assertRequiredPolicyKeys($policyInputs);
        $policyDecision = $this->policies->validatePolicyInputs(
            schoolId: $schoolId,
            classId: $classId,
            academicYearId: $academicYearId,
            termId: $termId,
            policyInputs: $policyInputs,
            subjectUserIds: $subjectUserIds,
        );
        if (! ($policyDecision['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($policyDecision['reason'] ?? 'report_policy_rejected'));
        }
        if ($subjectUserIds === []) {
            throw new InvalidAttendanceReport('protected_subject_map_required_before_storage');
        }
        $this->assertSanitizedReportPayload($documentPayload);

        $canonicalActorId = (string) ($auth['canonical_actor_id'] ?? $actorId);
        $inputSha = $this->hashJson([
            'action' => $action,
            'actor_id' => $canonicalActorId,
            'school_id' => $schoolId,
            'class_id' => $classId,
            'academic_year_id' => $academicYearId,
            'term_id' => $termId,
            'expected_revision' => $expectedRevision,
            'document_payload' => $documentPayload,
            'policy_inputs' => $policyInputs,
            'subject_user_ids' => $subjectUserIds,
        ]);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $callerService,
            $operationId,
            $canonicalActorId,
            $schoolId,
            $classId,
            $academicYearId,
            $termId,
            $expectedRevision,
            $documentPayload,
            $policyInputs,
            $policyDecision,
            $subjectUserIds,
            $auth,
            $action,
            $inputSha,
        ): AttendanceReportVersion {
            return DB::transaction(function () use (
                $callerService,
                $operationId,
                $canonicalActorId,
                $schoolId,
                $classId,
                $academicYearId,
                $termId,
                $expectedRevision,
                $documentPayload,
                $policyInputs,
                $policyDecision,
                $subjectUserIds,
                $auth,
                $action,
                $inputSha,
            ): AttendanceReportVersion {
                $existingOutcome = ReportCommandOutcome::query()
                    ->where('caller_service', $callerService)
                    ->where('operation_id', $operationId)
                    ->lockForUpdate()
                    ->first();

                if ($existingOutcome !== null) {
                    if ($existingOutcome->input_sha256 !== $inputSha || $existingOutcome->actor_id !== $canonicalActorId) {
                        throw new InvalidAttendanceReport('report_operation_idempotency_conflict');
                    }
                    $versionId = (string) ($existingOutcome->outcome_payload['version_id'] ?? '');

                    return AttendanceReportVersion::query()->findOrFail($versionId);
                }

                $doc = AttendanceReportDocument::query()
                    ->where('class_id', $classId)
                    ->where('academic_year_id', $academicYearId)
                    ->where('term_id', $termId)
                    ->lockForUpdate()
                    ->first();

                if ($expectedRevision === null || $expectedRevision === 0) {
                    if ($doc !== null) {
                        throw new InvalidAttendanceReport('report_document_already_exists');
                    }
                    $revision = 1;
                    $predecessorSha = null;
                    $authorId = $canonicalActorId;
                    $editorIds = [];
                    $doc = AttendanceReportDocument::query()->create([
                        'school_id' => $schoolId,
                        'class_id' => $classId,
                        'academic_year_id' => $academicYearId,
                        'term_id' => $termId,
                        'state' => 'draft',
                        'current_revision' => 1,
                        'assignment_revision' => (int) ($auth['assignment_revision'] ?? 1),
                        'hold_active' => (bool) ($policyDecision['hold_active'] ?? false),
                        'hold_ref' => $policyDecision['hold_ref'] ?? null,
                    ]);
                } else {
                    if ($doc === null) {
                        throw new InvalidAttendanceReport('report_document_not_found');
                    }
                    if ($doc->current_revision !== $expectedRevision) {
                        throw new InvalidAttendanceReport('report_revision_conflict');
                    }
                    if ($doc->state === 'approved') {
                        throw new InvalidAttendanceReport('approved_report_requires_reopen_before_edit');
                    }
                    /** @var AttendanceReportVersion $prevVersion */
                    $prevVersion = AttendanceReportVersion::query()
                        ->where('document_id', $doc->id)
                        ->where('revision', $doc->current_revision)
                        ->firstOrFail();

                    $revision = $doc->current_revision + 1;
                    $predecessorSha = $prevVersion->content_sha256;
                    $authorId = $prevVersion->author_id;
                    $editorIds = array_values(array_unique([...$prevVersion->editor_ids, $canonicalActorId]));
                    $doc->current_revision = $revision;
                    $doc->state = 'draft';
                    $doc->save();
                }

                $sourceBindingSha = (string) ($documentPayload['source_binding_sha256'] ?? $this->hashJson($documentPayload['sources'] ?? []));
                $templateSha = (string) ($documentPayload['template_sha256'] ?? hash('sha256', 'class_term_attendance_report:v1'));
                $contentSha = $this->hashJson([
                    'document_id' => $doc->id,
                    'revision' => $revision,
                    'predecessor_sha256' => $predecessorSha,
                    'source_binding_sha256' => $sourceBindingSha,
                    'template_sha256' => $templateSha,
                    'payload' => $documentPayload,
                ]);

                $version = AttendanceReportVersion::query()->create([
                    'school_id' => $schoolId,
                    'document_id' => $doc->id,
                    'revision' => $revision,
                    'state' => 'draft',
                    'predecessor_sha256' => $predecessorSha,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceBindingSha,
                    'template_sha256' => $templateSha,
                    'document_payload' => $documentPayload,
                    'policy_inputs' => $policyDecision['normalized_policies'] ?? $policyInputs,
                    'author_id' => $authorId,
                    'editor_ids' => $editorIds,
                ]);

                foreach (array_values(array_unique($subjectUserIds)) as $subjectId) {
                    AttendanceReportSubjectMap::query()->create([
                        'school_id' => $schoolId,
                        'document_id' => $doc->id,
                        'revision' => $revision,
                        'subject_user_id' => $subjectId,
                        'canonical_user_id' => $subjectId,
                        'subject_role' => 'student',
                        'erasure_status' => in_array($subjectId, $policyDecision['erasure_restricted_subjects'] ?? [], true) ? 'restricted' : 'active',
                        'hold_ref' => $policyDecision['hold_ref'] ?? null,
                    ]);
                }

                AttendanceReportAudit::query()->create([
                    'school_id' => $schoolId,
                    'document_id' => $doc->id,
                    'revision' => $revision,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActorId,
                    'action' => $action,
                    'before_sha256' => $predecessorSha,
                    'after_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceBindingSha,
                    'policy_snapshot' => $policyInputs,
                ]);

                ReportCommandOutcome::query()->create([
                    'school_id' => $schoolId,
                    'caller_service' => $callerService,
                    'operation_id' => $operationId,
                    'document_id' => $doc->id,
                    'actor_id' => $canonicalActorId,
                    'action' => $action,
                    'status' => 'applied',
                    'input_sha256' => $inputSha,
                    'revision' => $revision,
                    'outcome_payload' => [
                        'document_id' => $doc->id,
                        'version_id' => $version->id,
                        'revision' => $revision,
                        'content_sha256' => $contentSha,
                    ],
                ]);

                return $version;
            });
        });
    }

    public function readVersion(
        string $actorId,
        string $schoolId,
        string $documentId,
        ?int $revision = null,
        string $action = 'read',
    ): AttendanceReportVersion {
        $auth = $this->admitAction($actorId, $schoolId, $action, ['document_id' => $documentId]);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($documentId, $revision, $auth): AttendanceReportVersion {
            /** @var AttendanceReportDocument $doc */
            $doc = AttendanceReportDocument::query()->findOrFail($documentId);
            if ($doc->erasure_restricted && empty($auth['archive_reopen_policy_approved'])) {
                throw new InvalidAttendanceReport('report_disclosure_restricted_by_erasure');
            }
            $targetRev = $revision ?? $doc->current_revision;

            return AttendanceReportVersion::query()
                ->where('document_id', $doc->id)
                ->where('revision', $targetRev)
                ->firstOrFail();
        });
    }

    public function confirmByAuthor(
        string $actorId,
        string $schoolId,
        string $documentId,
        int $expectedRevision,
        string $expectedContentSha256,
    ): AttendanceReportVersion {
        $auth = $this->admitAction($actorId, $schoolId, 'author_confirm', ['document_id' => $documentId]);
        $canonicalActorId = (string) ($auth['canonical_actor_id'] ?? $actorId);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $canonicalActorId,
            $documentId,
            $expectedRevision,
            $expectedContentSha256,
        ): AttendanceReportVersion {
            return DB::transaction(function () use (
                $canonicalActorId,
                $documentId,
                $expectedRevision,
                $expectedContentSha256,
            ): AttendanceReportVersion {
                /** @var AttendanceReportDocument $doc */
                $doc = AttendanceReportDocument::query()->lockForUpdate()->findOrFail($documentId);
                if ($doc->current_revision !== $expectedRevision) {
                    throw new InvalidAttendanceReport('report_revision_conflict');
                }
                /** @var AttendanceReportVersion $version */
                $version = AttendanceReportVersion::query()
                    ->where('document_id', $doc->id)
                    ->where('revision', $expectedRevision)
                    ->firstOrFail();

                if ($version->author_id !== $canonicalActorId) {
                    throw new InvalidAttendanceReport('author_confirmation_requires_revision_author');
                }
                if ($version->content_sha256 !== $expectedContentSha256) {
                    throw new InvalidAttendanceReport('author_confirmation_content_hash_mismatch');
                }

                $version->author_confirmation = [
                    'actor_id' => $canonicalActorId,
                    'confirmed_at' => CarbonImmutable::now()->toIso8601String(),
                    'content_sha256' => $version->content_sha256,
                ];
                $version->save();

                return $version;
            });
        });
    }

    public function decideReview(
        string $reviewerActorId,
        string $schoolId,
        string $documentId,
        int $expectedRevision,
        string $expectedContentSha256,
        string $expectedSourceBindingSha256,
        string $result,
        string $note = '',
    ): AttendanceReportVersion {
        if (! in_array($result, ['accepted', 'returned'], true)) {
            throw new InvalidAttendanceReport('invalid_review_result');
        }
        $auth = $this->admitAction($reviewerActorId, $schoolId, 'review', ['document_id' => $documentId]);
        $canonicalReviewer = (string) ($auth['canonical_actor_id'] ?? $reviewerActorId);
        $mergedIds = array_values(array_unique([$canonicalReviewer, ...($auth['merged_account_ids'] ?? [])]));
        $overlapApproved = (bool) ($auth['review_overlap_policy_approved'] ?? false);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $canonicalReviewer,
            $mergedIds,
            $overlapApproved,
            $documentId,
            $expectedRevision,
            $expectedContentSha256,
            $expectedSourceBindingSha256,
            $result,
            $note,
        ): AttendanceReportVersion {
            return DB::transaction(function () use (
                $canonicalReviewer,
                $mergedIds,
                $overlapApproved,
                $documentId,
                $expectedRevision,
                $expectedContentSha256,
                $expectedSourceBindingSha256,
                $result,
                $note,
            ): AttendanceReportVersion {
                /** @var AttendanceReportDocument $doc */
                $doc = AttendanceReportDocument::query()->lockForUpdate()->findOrFail($documentId);
                if ($doc->current_revision !== $expectedRevision) {
                    throw new InvalidAttendanceReport('report_revision_conflict');
                }
                /** @var AttendanceReportVersion $version */
                $version = AttendanceReportVersion::query()
                    ->where('document_id', $doc->id)
                    ->where('revision', $expectedRevision)
                    ->firstOrFail();

                if (! $overlapApproved && in_array($version->author_id, $mergedIds, true)) {
                    throw new InvalidAttendanceReport('reviewer_cannot_be_revision_author');
                }
                if ($version->content_sha256 !== $expectedContentSha256) {
                    throw new InvalidAttendanceReport('review_content_hash_mismatch');
                }
                if ($version->source_binding_sha256 !== $expectedSourceBindingSha256) {
                    throw new InvalidAttendanceReport('review_source_binding_hash_mismatch');
                }

                $doc->state = $result === 'accepted' ? 'in_review' : 'draft';
                $doc->save();

                $version->state = $doc->state;
                $version->review_decision = [
                    'actor_id' => $canonicalReviewer,
                    'decided_at' => CarbonImmutable::now()->toIso8601String(),
                    'result' => $result,
                    'note' => $note,
                    'content_sha256' => $version->content_sha256,
                    'source_binding_sha256' => $version->source_binding_sha256,
                ];
                if ($result !== 'accepted') {
                    $version->preview_binding = null;
                }
                $version->save();

                return $version;
            });
        });
    }

    public function issueConfirmablePreview(
        string $approverActorId,
        string $schoolId,
        string $documentId,
        int $expectedRevision,
        string $operationId,
        CarbonImmutable $now,
    ): AttendanceReportApprovalPreview {
        $auth = $this->admitAction($approverActorId, $schoolId, 'school_approve', ['document_id' => $documentId]);
        $canonicalApprover = (string) ($auth['canonical_actor_id'] ?? $approverActorId);
        $mergedApproverIds = array_values(array_unique([$canonicalApprover, ...($auth['merged_account_ids'] ?? [])]));

        /** @var array{doc: AttendanceReportDocument, version: AttendanceReportVersion, term: ?AcademicTerm} $loaded */
        $loaded = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($documentId, $expectedRevision): array {
            /** @var AttendanceReportDocument $doc */
            $doc = AttendanceReportDocument::query()->findOrFail($documentId);
            if ($doc->current_revision !== $expectedRevision) {
                throw new InvalidAttendanceReport('report_revision_conflict');
            }
            /** @var AttendanceReportVersion $version */
            $version = AttendanceReportVersion::query()
                ->where('document_id', $doc->id)
                ->where('revision', $expectedRevision)
                ->firstOrFail();
            $term = AcademicTerm::query()->find($doc->term_id);

            return ['doc' => $doc, 'version' => $version, 'term' => $term];
        });

        $doc = $loaded['doc'];
        $version = $loaded['version'];
        $term = $loaded['term'];

        $policyDecision = $this->policies->validatePolicyInputs(
            schoolId: $schoolId,
            classId: $doc->class_id,
            academicYearId: $doc->academic_year_id,
            termId: $doc->term_id,
            policyInputs: $version->policy_inputs,
        );

        $blockers = [];
        if (! ($policyDecision['allowed'] ?? false)) {
            $blockers = [...$blockers, ...($policyDecision['blockers'] ?? ['approved_report_policies_unavailable'])];
        }

        if (in_array($version->author_id, $mergedApproverIds, true)) {
            $blockers[] = 'approver_must_differ_from_author';
        }
        foreach ($version->editor_ids as $editorId) {
            if (in_array((string) $editorId, $mergedApproverIds, true)) {
                $blockers[] = 'approver_must_differ_from_editors';
                break;
            }
        }

        $authorConf = $version->author_confirmation;
        if (! is_array($authorConf) || ($authorConf['content_sha256'] ?? '') !== $version->content_sha256) {
            $blockers[] = 'author_confirmation_missing_or_stale';
        }

        $review = $version->review_decision;
        if (
            ! is_array($review)
            || ($review['result'] ?? '') !== 'accepted'
            || ($review['content_sha256'] ?? '') !== $version->content_sha256
            || ($review['source_binding_sha256'] ?? '') !== $version->source_binding_sha256
        ) {
            $blockers[] = 'review_acceptance_missing_or_stale';
        }

        $payload = $version->document_payload;
        if (($payload['completeness'] ?? 'complete') !== 'complete' || ($payload['validity'] ?? 'current') !== 'current') {
            $blockers[] = 'report_sources_incomplete_or_stale';
        }
        if ((int) ($payload['unmarked_opportunities'] ?? 0) > 0 || (int) ($payload['unresolved_planned_sessions'] ?? 0) > 0) {
            $blockers[] = 'unmarked_or_unresolved_sessions_present';
        }

        $termEnded = (bool) ($payload['term_ended'] ?? true);
        if ($term !== null && $term->ends_on !== null) {
            $endsOn = CarbonImmutable::parse((string) $term->ends_on)->endOfDay();
            if ($now->lessThanOrEqualTo($endsOn)) {
                $termEnded = false;
            }
        }
        if (! $termEnded) {
            $blockers[] = 'term_not_yet_ended';
        }

        foreach (($payload['author_assertions'] ?? []) as $assertion) {
            if (is_array($assertion) && ($assertion['kind'] ?? '') === 'correction_request' && ($assertion['status'] ?? 'open') !== 'resolved') {
                $blockers[] = 'unresolved_correction_request_present';
                break;
            }
        }
        foreach (($payload['ai_inferences'] ?? []) as $inference) {
            if (is_array($inference) && empty($inference['reviewed_by_human'])) {
                $blockers[] = 'unreviewed_ai_inference_present';
                break;
            }
        }

        $blockers = array_values(array_unique($blockers));
        $confirmable = $blockers === [];
        $ttlSeconds = min(300, max(1, (int) ($policyDecision['preview_ttl_seconds'] ?? 300)));
        $issuedAt = $now->utc()->format('Y-m-d\TH:i:s\Z');
        $expiresAt = $now->utc()->addSeconds($ttlSeconds)->format('Y-m-d\TH:i:s\Z');
        $previewId = (string) Str::uuid7();

        $bindingPayload = [
            'preview_id' => $previewId,
            'operation_id' => $operationId,
            'actor_id' => $canonicalApprover,
            'school_id' => $schoolId,
            'document_id' => $doc->id,
            'revision' => $version->revision,
            'assignment_revision' => $doc->assignment_revision,
            'effect' => 'approve_school_document_version',
            'content_sha256' => $version->content_sha256,
            'source_binding_sha256' => $version->source_binding_sha256,
            'policy_inputs' => $version->policy_inputs,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ];
        $bindingSha = $this->hashJson($bindingPayload);

        if ($confirmable) {
            $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($version, $bindingPayload, $bindingSha): void {
                $version->preview_binding = [...$bindingPayload, 'binding_sha256' => $bindingSha];
                $version->save();
            });
        }

        return new AttendanceReportApprovalPreview(
            previewId: $previewId,
            operationId: $operationId,
            actorId: $canonicalApprover,
            schoolId: $schoolId,
            documentId: $doc->id,
            revision: $version->revision,
            effect: 'approve_school_document_version',
            contentSha256: $version->content_sha256,
            sourceBindingSha256: $version->source_binding_sha256,
            bindingSha256: $bindingSha,
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            confirmable: $confirmable,
            blockers: $blockers,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function approveSchoolDocumentVersion(
        string $callerService,
        string $operationId,
        string $approverActorId,
        string $schoolId,
        string $documentId,
        int $expectedRevision,
        string $previewId,
        string $expectedBindingSha256,
        string $expectedContentSha256,
        string $expectedSourceBindingSha256,
        CarbonImmutable $now,
        ?string $liveSourceBindingSha256 = null,
    ): array {
        $auth = $this->admitAction($approverActorId, $schoolId, 'school_approve', ['document_id' => $documentId]);
        $canonicalApprover = (string) ($auth['canonical_actor_id'] ?? $approverActorId);
        $mergedApproverIds = array_values(array_unique([$canonicalApprover, ...($auth['merged_account_ids'] ?? [])]));

        /** @var array{doc: AttendanceReportDocument, version: AttendanceReportVersion} $snapshot */
        $snapshot = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($documentId, $expectedRevision): array {
            /** @var AttendanceReportDocument $doc */
            $doc = AttendanceReportDocument::query()->findOrFail($documentId);
            /** @var AttendanceReportVersion $version */
            $version = AttendanceReportVersion::query()
                ->where('document_id', $doc->id)
                ->where('revision', $expectedRevision)
                ->firstOrFail();

            return ['doc' => $doc, 'version' => $version];
        });

        $policyDecision = $this->policies->validatePolicyInputs(
            schoolId: $schoolId,
            classId: $snapshot['doc']->class_id,
            academicYearId: $snapshot['doc']->academic_year_id,
            termId: $snapshot['doc']->term_id,
            policyInputs: $snapshot['version']->policy_inputs,
        );
        if (! ($policyDecision['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($policyDecision['reason'] ?? 'approval_policy_withdrawn_or_invalid'));
        }

        $inputSha = $this->hashJson([
            'action' => 'approve_school_document_version',
            'actor_id' => $canonicalApprover,
            'document_id' => $documentId,
            'revision' => $expectedRevision,
            'preview_id' => $previewId,
            'binding_sha256' => $expectedBindingSha256,
            'content_sha256' => $expectedContentSha256,
            'source_binding_sha256' => $expectedSourceBindingSha256,
        ]);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $callerService,
            $operationId,
            $canonicalApprover,
            $mergedApproverIds,
            $schoolId,
            $documentId,
            $expectedRevision,
            $previewId,
            $expectedBindingSha256,
            $expectedContentSha256,
            $expectedSourceBindingSha256,
            $now,
            $liveSourceBindingSha256,
            $inputSha,
        ): array {
            return DB::transaction(function () use (
                $callerService,
                $operationId,
                $canonicalApprover,
                $mergedApproverIds,
                $schoolId,
                $documentId,
                $expectedRevision,
                $previewId,
                $expectedBindingSha256,
                $expectedContentSha256,
                $expectedSourceBindingSha256,
                $now,
                $liveSourceBindingSha256,
                $inputSha,
            ): array {
                $existingOutcome = ReportCommandOutcome::query()
                    ->where('caller_service', $callerService)
                    ->where('operation_id', $operationId)
                    ->lockForUpdate()
                    ->first();

                if ($existingOutcome !== null) {
                    if ($existingOutcome->status === 'cancelled') {
                        throw new InvalidAttendanceReport('operation_already_cancelled');
                    }
                    if ($existingOutcome->input_sha256 !== $inputSha || $existingOutcome->actor_id !== $canonicalApprover) {
                        throw new InvalidAttendanceReport('approval_operation_idempotency_conflict');
                    }

                    return $existingOutcome->outcome_payload;
                }

                /** @var AttendanceReportDocument $doc */
                $doc = AttendanceReportDocument::query()->lockForUpdate()->findOrFail($documentId);
                if ($doc->current_revision !== $expectedRevision) {
                    throw new InvalidAttendanceReport('report_revision_conflict');
                }
                /** @var AttendanceReportVersion $version */
                $version = AttendanceReportVersion::query()
                    ->where('document_id', $doc->id)
                    ->where('revision', $expectedRevision)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (in_array($version->author_id, $mergedApproverIds, true)) {
                    throw new InvalidAttendanceReport('approver_must_differ_from_author');
                }
                foreach ($version->editor_ids as $editorId) {
                    if (in_array((string) $editorId, $mergedApproverIds, true)) {
                        throw new InvalidAttendanceReport('approver_must_differ_from_editors');
                    }
                }

                $preview = $version->preview_binding;
                if (! is_array($preview)) {
                    throw new InvalidAttendanceReport('confirmable_preview_required');
                }
                if (($preview['preview_id'] ?? '') !== $previewId || ($preview['operation_id'] ?? '') !== $operationId) {
                    throw new InvalidAttendanceReport('preview_operation_binding_mismatch');
                }
                if (($preview['actor_id'] ?? '') !== $canonicalApprover) {
                    throw new InvalidAttendanceReport('preview_actor_binding_mismatch');
                }
                if ((int) ($preview['assignment_revision'] ?? 0) !== $doc->assignment_revision) {
                    throw new InvalidAttendanceReport('preview_assignment_revision_stale');
                }
                if (($preview['binding_sha256'] ?? '') !== $expectedBindingSha256) {
                    throw new InvalidAttendanceReport('preview_binding_sha256_mismatch');
                }
                if ($version->content_sha256 !== $expectedContentSha256 || ($preview['content_sha256'] ?? '') !== $expectedContentSha256) {
                    throw new InvalidAttendanceReport('approval_content_sha256_mismatch');
                }
                $currentSourceSha = $liveSourceBindingSha256 ?? $version->source_binding_sha256;
                if ($currentSourceSha !== $expectedSourceBindingSha256 || $version->source_binding_sha256 !== $expectedSourceBindingSha256) {
                    throw new InvalidAttendanceReport('approval_source_binding_sha256_mismatch');
                }

                $expiresAt = CarbonImmutable::parse((string) $preview['expires_at']);
                if ($now->greaterThanOrEqualTo($expiresAt)) {
                    throw new InvalidAttendanceReport('preview_expired');
                }

                $approvalRecord = [
                    'approved_version_id' => $version->id,
                    'actor_id' => $canonicalApprover,
                    'at' => $now->utc()->format('Y-m-d\TH:i:s\Z'),
                    'preview_id' => $previewId,
                    'preview_binding_sha256' => $expectedBindingSha256,
                    'operation_id' => $operationId,
                    'effect' => 'approve_school_document_version',
                ];

                $version->state = 'approved';
                $version->school_approval = $approvalRecord;
                $version->save();

                $doc->state = 'approved';
                $doc->approved_revision = $version->revision;
                $doc->approved_version_id = $version->id;
                $doc->save();

                AttendanceReportAudit::query()->create([
                    'school_id' => $schoolId,
                    'document_id' => $doc->id,
                    'revision' => $version->revision,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalApprover,
                    'action' => 'school_approve',
                    'before_sha256' => $version->content_sha256,
                    'after_sha256' => $version->content_sha256,
                    'source_binding_sha256' => $version->source_binding_sha256,
                    'policy_snapshot' => $version->policy_inputs,
                ]);

                $outcomePayload = [
                    'status' => 'applied',
                    'effect' => 'approve_school_document_version',
                    'document_id' => $doc->id,
                    'approved_version_id' => $version->id,
                    'revision' => $version->revision,
                    'school_approval' => $approvalRecord,
                ];

                ReportCommandOutcome::query()->create([
                    'school_id' => $schoolId,
                    'caller_service' => $callerService,
                    'operation_id' => $operationId,
                    'document_id' => $doc->id,
                    'actor_id' => $canonicalApprover,
                    'action' => 'school_approve',
                    'status' => 'applied',
                    'input_sha256' => $inputSha,
                    'revision' => $version->revision,
                    'outcome_payload' => $outcomePayload,
                ]);

                return $outcomePayload;
            });
        });
    }

    public function reopenApprovedReport(
        string $callerService,
        string $operationId,
        string $actorId,
        string $schoolId,
        string $documentId,
        int $expectedApprovedRevision,
        string $reason,
        bool $classIsActive = true,
    ): AttendanceReportVersion {
        if (trim($reason) === '') {
            throw new InvalidAttendanceReport('reopen_reason_required');
        }
        $auth = $this->admitAction($actorId, $schoolId, 'reopen', ['document_id' => $documentId]);
        if (! $classIsActive && empty($auth['archive_reopen_policy_approved'])) {
            throw new InvalidAttendanceReport('inactive_class_reopen_requires_archive_policy');
        }
        $canonicalActorId = (string) ($auth['canonical_actor_id'] ?? $actorId);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $callerService,
            $operationId,
            $canonicalActorId,
            $schoolId,
            $documentId,
            $expectedApprovedRevision,
            $reason,
        ): AttendanceReportVersion {
            return DB::transaction(function () use (
                $callerService,
                $operationId,
                $canonicalActorId,
                $schoolId,
                $documentId,
                $expectedApprovedRevision,
                $reason,
            ): AttendanceReportVersion {
                /** @var AttendanceReportDocument $doc */
                $doc = AttendanceReportDocument::query()->lockForUpdate()->findOrFail($documentId);
                if ($doc->state !== 'approved' || $doc->current_revision !== $expectedApprovedRevision) {
                    throw new InvalidAttendanceReport('reopen_requires_current_approved_revision');
                }
                /** @var AttendanceReportVersion $approvedVersion */
                $approvedVersion = AttendanceReportVersion::query()
                    ->where('document_id', $doc->id)
                    ->where('revision', $expectedApprovedRevision)
                    ->firstOrFail();

                $newRevision = $expectedApprovedRevision + 1;
                $contentSha = $this->hashJson([
                    'document_id' => $doc->id,
                    'revision' => $newRevision,
                    'predecessor_sha256' => $approvedVersion->content_sha256,
                    'source_binding_sha256' => $approvedVersion->source_binding_sha256,
                    'template_sha256' => $approvedVersion->template_sha256,
                    'payload' => $approvedVersion->document_payload,
                ]);

                $reopenedVersion = AttendanceReportVersion::query()->create([
                    'school_id' => $schoolId,
                    'document_id' => $doc->id,
                    'revision' => $newRevision,
                    'state' => 'draft',
                    'predecessor_sha256' => $approvedVersion->content_sha256,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $approvedVersion->source_binding_sha256,
                    'template_sha256' => $approvedVersion->template_sha256,
                    'document_payload' => $approvedVersion->document_payload,
                    'policy_inputs' => $approvedVersion->policy_inputs,
                    'author_id' => $approvedVersion->author_id,
                    'editor_ids' => array_values(array_unique([...$approvedVersion->editor_ids, $canonicalActorId])),
                    'author_confirmation' => null,
                    'review_decision' => null,
                    'preview_binding' => null,
                    'school_approval' => null,
                ]);

                $doc->state = 'reopened';
                $doc->current_revision = $newRevision;
                $doc->save();

                AttendanceReportAudit::query()->create([
                    'school_id' => $schoolId,
                    'document_id' => $doc->id,
                    'revision' => $newRevision,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActorId,
                    'action' => 'reopen',
                    'reason' => $reason,
                    'before_sha256' => $approvedVersion->content_sha256,
                    'after_sha256' => $contentSha,
                    'source_binding_sha256' => $approvedVersion->source_binding_sha256,
                    'policy_snapshot' => $approvedVersion->policy_inputs,
                ]);

                ReportCommandOutcome::query()->create([
                    'school_id' => $schoolId,
                    'caller_service' => $callerService,
                    'operation_id' => $operationId,
                    'document_id' => $doc->id,
                    'actor_id' => $canonicalActorId,
                    'action' => 'reopen',
                    'status' => 'applied',
                    'input_sha256' => $this->hashJson(['reopen' => $documentId, 'rev' => $expectedApprovedRevision, 'reason' => $reason]),
                    'revision' => $newRevision,
                    'outcome_payload' => [
                        'document_id' => $doc->id,
                        'version_id' => $reopenedVersion->id,
                        'revision' => $newRevision,
                        'predecessor_sha256' => $approvedVersion->content_sha256,
                    ],
                ]);

                return $reopenedVersion;
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function status(
        string $callerService,
        string $operationId,
        string $actorId,
        string $schoolId,
        string $documentId,
    ): array {
        $this->admitAction($actorId, $schoolId, 'status', ['document_id' => $documentId]);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($callerService, $operationId, $documentId): array {
            $outcome = ReportCommandOutcome::query()
                ->where('caller_service', $callerService)
                ->where('operation_id', $operationId)
                ->first();

            if ($outcome === null) {
                return ['operation_id' => $operationId, 'status' => 'absent', 'document_id' => $documentId];
            }
            if ($outcome->document_id !== $documentId) {
                throw new InvalidAttendanceReport('status_operation_document_scope_mismatch');
            }

            return [
                'operation_id' => $operationId,
                'status' => $outcome->status,
                'document_id' => $outcome->document_id,
                'revision' => $outcome->revision,
                'outcome' => $outcome->outcome_payload,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(
        string $callerService,
        string $operationId,
        string $actorId,
        string $schoolId,
        string $documentId,
        string $reason,
    ): array {
        $auth = $this->admitAction($actorId, $schoolId, 'cancel', ['document_id' => $documentId]);
        $canonicalActorId = (string) ($auth['canonical_actor_id'] ?? $actorId);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $callerService,
            $operationId,
            $canonicalActorId,
            $schoolId,
            $documentId,
            $reason,
        ): array {
            return DB::transaction(function () use (
                $callerService,
                $operationId,
                $canonicalActorId,
                $schoolId,
                $documentId,
                $reason,
            ): array {
                $existing = ReportCommandOutcome::query()
                    ->where('caller_service', $callerService)
                    ->where('operation_id', $operationId)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if ($existing->document_id !== $documentId) {
                        throw new InvalidAttendanceReport('cancel_operation_document_scope_mismatch');
                    }
                    if ($existing->status === 'applied') {
                        return [
                            'operation_id' => $operationId,
                            'status' => 'applied',
                            'cancel_ignored' => true,
                            'outcome' => $existing->outcome_payload,
                        ];
                    }

                    return [
                        'operation_id' => $operationId,
                        'status' => $existing->status,
                        'outcome' => $existing->outcome_payload,
                    ];
                }

                $payload = [
                    'operation_id' => $operationId,
                    'status' => 'cancelled',
                    'effect' => 'no_effect',
                    'reason' => $reason,
                ];

                ReportCommandOutcome::query()->create([
                    'school_id' => $schoolId,
                    'caller_service' => $callerService,
                    'operation_id' => $operationId,
                    'document_id' => $documentId,
                    'actor_id' => $canonicalActorId,
                    'action' => 'cancel',
                    'status' => 'cancelled',
                    'input_sha256' => $this->hashJson(['cancel' => $operationId, 'document_id' => $documentId]),
                    'revision' => null,
                    'outcome_payload' => $payload,
                ]);

                return $payload;
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function reconcileOperation(
        string $callerService,
        string $operationId,
        string $actorId,
        string $schoolId,
        string $documentId,
    ): array {
        $this->admitAction($actorId, $schoolId, 'reconcile', ['document_id' => $documentId]);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($callerService, $operationId, $documentId): array {
            $outcome = ReportCommandOutcome::query()
                ->where('caller_service', $callerService)
                ->where('operation_id', $operationId)
                ->first();

            if ($outcome === null) {
                return [
                    'operation_id' => $operationId,
                    'status' => 'absent',
                    'reconciled' => true,
                    'document_id' => $documentId,
                ];
            }
            if ($outcome->document_id !== $documentId) {
                throw new InvalidAttendanceReport('reconcile_operation_document_scope_mismatch');
            }

            return [
                'operation_id' => $operationId,
                'status' => $outcome->status,
                'reconciled' => true,
                'document_id' => $outcome->document_id,
                'revision' => $outcome->revision,
                'outcome' => $outcome->outcome_payload,
            ];
        });
    }

    public function applyLifecycleAction(
        string $actorId,
        string $schoolId,
        string $documentId,
        string $lifecycleAction,
    ): AttendanceReportDocument {
        $this->admitAction($actorId, $schoolId, 'reconcile', ['document_id' => $documentId]);

        /** @var AttendanceReportDocument $doc */
        $doc = $this->tenant->runFor(new TenantKey('school', $schoolId), fn () => AttendanceReportDocument::query()->findOrFail($documentId));
        /** @var AttendanceReportVersion $ver */
        $ver = $this->tenant->runFor(new TenantKey('school', $schoolId), fn () => AttendanceReportVersion::query()
            ->where('document_id', $doc->id)
            ->where('revision', $doc->current_revision)
            ->firstOrFail());

        $policyDecision = $this->policies->validatePolicyInputs(
            schoolId: $schoolId,
            classId: $doc->class_id,
            academicYearId: $doc->academic_year_id,
            termId: $doc->term_id,
            policyInputs: $ver->policy_inputs,
        );

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($doc, $lifecycleAction, $policyDecision): AttendanceReportDocument {
            return DB::transaction(function () use ($doc, $lifecycleAction, $policyDecision): AttendanceReportDocument {
                $holdActive = (bool) ($policyDecision['hold_active'] ?? $doc->hold_active);
                if ($lifecycleAction === 'purge') {
                    if ($holdActive) {
                        throw new InvalidAttendanceReport('purge_blocked_by_active_legal_or_retention_hold');
                    }
                    throw new InvalidAttendanceReport('purge_requires_expired_retention_window');
                }
                if ($lifecycleAction === 'restrict_erasure') {
                    $doc->erasure_restricted = true;
                    $doc->restricted_at = CarbonImmutable::now();
                    $doc->hold_active = $holdActive;
                    $doc->save();
                }

                return $doc;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $policyInputs
     */
    private function assertRequiredPolicyKeys(array $policyInputs): void
    {
        foreach (self::REQUIRED_POLICY_KEYS as $key) {
            if (! array_key_exists($key, $policyInputs) || $policyInputs[$key] === null || $policyInputs[$key] === '') {
                throw new InvalidAttendanceReport("missing_policy_input:{$key}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertSanitizedReportPayload(array $payload): void
    {
        $forbiddenKeys = ['student_full_name', 'raw_ai_transcript', 'bearer_token', 'session_cookie', 'medical_diagnosis', 'third_party_narrative'];
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach ($forbiddenKeys as $forbidden) {
            if (str_contains($encoded, '"'.$forbidden.'"')) {
                throw new InvalidAttendanceReport("forbidden_sensitive_field_in_report:{$forbidden}");
            }
        }
        foreach (($payload['author_assertions'] ?? []) as $assertion) {
            if (is_array($assertion) && (! empty($assertion['student_name']) || ! empty($assertion['third_party_personal_data']))) {
                throw new InvalidAttendanceReport('third_party_or_student_name_in_author_assertion_forbidden');
            }
        }
    }

    private function assertOutsideTransaction(string $reason): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException($reason);
        }
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function hashJson(array $value): string
    {
        return hash('sha256', $this->canonicalJson($value));
    }

    private function canonicalJson(mixed $value): string
    {
        if (! is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (array_is_list($value)) {
            return '['.implode(',', array_map($this->canonicalJson(...), $value)).']';
        }
        ksort($value);
        $parts = [];
        foreach ($value as $k => $v) {
            $parts[] = json_encode((string) $k, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).':'.$this->canonicalJson($v);
        }

        return '{'.implode(',', $parts).'}';
    }
}
