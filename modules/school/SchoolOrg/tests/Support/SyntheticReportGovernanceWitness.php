<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use LogicException;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ReportAuthorityPort;
use SchoolOrg\Contracts\ReportPolicyPort;

/**
 * Synthetic witness for P03 (I06, I07, I08) report authority, policy, and independent source admissions.
 */
final class SyntheticReportGovernanceWitness implements
    AttendanceGroupMembershipReadAdmission,
    AttendanceRosterReadAdmission,
    AttendanceSessionReadAdmission,
    ReportAuthorityPort,
    ReportPolicyPort
{
    /** @var array<string, array<string, mixed>> */
    public array $actorGrants = [];

    /** @var array<string, bool> */
    public array $sourceAdmissions = [
        'roster' => false,
        'group_membership' => false,
        'session' => false,
    ];

    public bool $policiesApproved = true;
    public ?string $policyRejectionReason = null;
    /** @var list<string> */
    public array $policyBlockers = [];
    public int $previewTtlSeconds = 300;
    public bool $holdActive = false;
    public bool $holdLookupFails = false;
    /** @var list<string> */
    public array $erasureRestrictedSubjects = [];

    /**
     * @param  list<string>  $allowedActions
     * @param  list<string>  $roles
     * @param  list<string>  $mergedAccountIds
     */
    public function grantActor(
        string $actorId,
        string $schoolId,
        array $allowedActions,
        array $roles = ['homeroom'],
        ?string $canonicalActorId = null,
        array $mergedAccountIds = [],
        int $assignmentRevision = 1,
        bool $reviewOverlapApproved = false,
        bool $archiveReopenApproved = false,
    ): void {
        $this->actorGrants[$actorId] = [
            'school_id' => $schoolId,
            'actions' => $allowedActions,
            'roles' => $roles,
            'canonical_actor_id' => $canonicalActorId ?? $actorId,
            'merged_account_ids' => $mergedAccountIds,
            'assignment_revision' => $assignmentRevision,
            'review_overlap_policy_approved' => $reviewOverlapApproved,
            'archive_reopen_policy_approved' => $archiveReopenApproved,
        ];
    }

    public function revokeActor(string $actorId): void
    {
        unset($this->actorGrants[$actorId]);
    }

    public function authorizePrincipalAndAction(
        string $actorId,
        string $schoolId,
        string $action,
        array $objectScope,
        array $credentialEnvelope = [],
    ): array {
        $grant = $this->actorGrants[$actorId] ?? null;
        if ($grant === null || $grant['school_id'] !== $schoolId) {
            return [
                'allowed' => false,
                'reason' => 'principal_or_school_scope_denied',
                'canonical_actor_id' => $actorId,
                'merged_account_ids' => [],
                'principal_revision' => 1,
                'session_revision' => 1,
                'assignment_revision' => 1,
                'roles' => [],
            ];
        }

        // Contingent/general teacher roles alone never grant report actions unless action is in allowedActions
        if (! in_array($action, $grant['actions'], true)) {
            return [
                'allowed' => false,
                'reason' => "action_not_granted:{$action}",
                'canonical_actor_id' => $grant['canonical_actor_id'],
                'merged_account_ids' => $grant['merged_account_ids'],
                'principal_revision' => 1,
                'session_revision' => 1,
                'assignment_revision' => $grant['assignment_revision'],
                'roles' => $grant['roles'],
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'canonical_actor_id' => $grant['canonical_actor_id'],
            'merged_account_ids' => $grant['merged_account_ids'],
            'principal_revision' => 1,
            'session_revision' => 1,
            'assignment_revision' => $grant['assignment_revision'],
            'roles' => $grant['roles'],
            'review_overlap_policy_approved' => $grant['review_overlap_policy_approved'],
            'archive_reopen_policy_approved' => $grant['archive_reopen_policy_approved'],
        ];
    }

    public function validatePolicyInputs(
        string $schoolId,
        string $classId,
        string $academicYearId,
        string $termId,
        array $policyInputs,
        array $subjectUserIds = [],
    ): array {
        if ($this->holdLookupFails) {
            throw new LogicException('hold_policy_lookup_unavailable');
        }

        if (! $this->policiesApproved) {
            return [
                'allowed' => false,
                'reason' => $this->policyRejectionReason ?? 'policy_inputs_withdrawn_or_unapproved',
                'blockers' => $this->policyBlockers !== [] ? $this->policyBlockers : ['policy_inputs_withdrawn_or_unapproved'],
                'normalized_policies' => $policyInputs,
                'preview_ttl_seconds' => $this->previewTtlSeconds,
                'hold_active' => $this->holdActive,
                'hold_ref' => $this->holdActive ? 'hold-active-1' : null,
                'erasure_restricted_subjects' => $this->erasureRestrictedSubjects,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'blockers' => [],
            'normalized_policies' => $policyInputs,
            'preview_ttl_seconds' => $this->previewTtlSeconds,
            'hold_active' => $this->holdActive,
            'hold_ref' => $this->holdActive ? 'hold-active-1' : null,
            'erasure_restricted_subjects' => $this->erasureRestrictedSubjects,
        ];
    }

    public function assertCurrent(string $actorId, ClassTermContext $context): void
    {
        // Determined by which interface method is invoked via dedicated helper or default check
        if (! ($this->sourceAdmissions['roster'] ?? false)) {
            throw new LogicException('report_roster_read_admission_denied');
        }
    }
}
