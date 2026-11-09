<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ReportAuthorityPort
{
    /**
     * @param  array<string, mixed>  $objectScope
     * @param  array<string, mixed>  $credentialEnvelope
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     canonical_actor_id: string,
     *     merged_account_ids: list<string>,
     *     principal_revision: int,
     *     session_revision: int,
     *     assignment_revision: int,
     *     roles: list<string>,
     *     review_overlap_policy_approved?: bool,
     *     archive_reopen_policy_approved?: bool
     * }
     */
    public function authorizePrincipalAndAction(
        string $actorId,
        string $schoolId,
        string $action,
        array $objectScope,
        array $credentialEnvelope = [],
    ): array;
}
