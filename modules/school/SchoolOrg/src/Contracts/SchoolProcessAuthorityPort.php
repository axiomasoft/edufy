<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolProcessAuthorityPort
{
    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $credentialEnvelope
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     canonical_actor_id: string,
     *     merged_account_ids: list<string>,
     *     roles: list<string>,
     *     assignment_revision: int
     * }
     */
    public function authorizeProcessAction(
        string $actorId,
        string $schoolId,
        string $processKind,
        string $action,
        array $scope,
        array $credentialEnvelope = [],
    ): array;

    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     visibility_revision: int,
     *     consent_verified: bool
     * }
     */
    public function authorizeRecipientVisibility(
        string $recipientId,
        string $studentId,
        string $schoolId,
        string $purpose,
    ): array;
}
