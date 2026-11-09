<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use SchoolOrg\Contracts\PublicCardAuthorityPort;

/**
 * Synthetic witness for P03 (I25) public school card publication/withdrawal authority & commit-time fence.
 */
final class SyntheticPublicCardAuthorityWitness implements PublicCardAuthorityPort
{
    /** @var array<string, array{school_id: string, role: string, actions: list<string>, grant_revision: int, revoke_at_commit: bool}> */
    public array $grants = [];

    /**
     * @param  list<string>  $actions
     */
    public function grantSchoolAdmin(
        string $actorId,
        string $schoolId,
        array $actions = ['publish', 'withdraw'],
        string $role = 'school-admin',
        int $grantRevision = 1,
        bool $revokeAtCommit = false,
    ): void {
        $this->grants[$actorId] = [
            'school_id' => $schoolId,
            'role' => $role,
            'actions' => $actions,
            'grant_revision' => $grantRevision,
            'revoke_at_commit' => $revokeAtCommit,
        ];
    }

    public function revokeActor(string $actorId): void
    {
        unset($this->grants[$actorId]);
    }

    public function authorizePublicCardMutation(
        string $actorId,
        string $schoolId,
        string $action,
        array $credentialEnvelope = [],
    ): array {
        if (($credentialEnvelope['acting_as'] ?? 'self') !== 'self' || ! empty($credentialEnvelope['ai_actor']) || ! empty($credentialEnvelope['service_bearer'])) {
            return [
                'allowed' => false,
                'reason' => 'forbidden:non_human_or_substituted_actor',
                'canonical_actor_id' => $actorId,
                'grant_revision' => 0,
            ];
        }

        $grant = $this->grants[$actorId] ?? null;
        if ($grant === null || $grant['school_id'] !== $schoolId) {
            return [
                'allowed' => false,
                'reason' => 'forbidden:actor_not_granted_for_school',
                'canonical_actor_id' => $actorId,
                'grant_revision' => 0,
            ];
        }

        // Only school-admin role with explicit public_card action is allowed (director, teacher, homeroom, parent, student, contingent-only are denied!)
        if ($grant['role'] !== 'school-admin' || ! in_array($action, $grant['actions'], true)) {
            return [
                'allowed' => false,
                'reason' => "forbidden:role_{$grant['role']}_cannot_{$action}_public_card",
                'canonical_actor_id' => $actorId,
                'grant_revision' => $grant['grant_revision'],
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'canonical_actor_id' => $actorId,
            'grant_revision' => $grant['grant_revision'],
        ];
    }

    public function verifyCommitTimeAuthority(
        string $actorId,
        string $schoolId,
        string $action,
        int $expectedGrantRevision,
    ): array {
        $grant = $this->grants[$actorId] ?? null;
        if ($grant === null || $grant['revoke_at_commit'] || $grant['grant_revision'] !== $expectedGrantRevision) {
            return [
                'allowed' => false,
                'reason' => 'commit_time_authority_revoked',
            ];
        }

        return ['allowed' => true, 'reason' => null];
    }
}
