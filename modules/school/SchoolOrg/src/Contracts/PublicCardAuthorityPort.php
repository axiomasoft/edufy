<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface PublicCardAuthorityPort
{
    /**
     * @param  array<string, mixed>  $credentialEnvelope
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     canonical_actor_id: string,
     *     grant_revision: int
     * }
     */
    public function authorizePublicCardMutation(
        string $actorId,
        string $schoolId,
        string $action,
        array $credentialEnvelope = [],
    ): array;

    /**
     * @return array{allowed: bool, reason: ?string}
     */
    public function verifyCommitTimeAuthority(
        string $actorId,
        string $schoolId,
        string $action,
        int $expectedGrantRevision,
    ): array;
}
