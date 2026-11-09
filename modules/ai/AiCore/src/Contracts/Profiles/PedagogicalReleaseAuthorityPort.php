<?php

declare(strict_types=1);

namespace AiCore\Contracts\Profiles;

/**
 * RP1: External azguard pedagogical profile author, releaser, school overlay selector, and revoke authority port.
 */
interface PedagogicalReleaseAuthorityPort
{
    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     actor_id: string,
     *     role: string,
     *     school_id: ?string,
     *     authority_revision: int
     * }
     */
    public function authorizeProfileAction(
        string $actorId,
        string $action,
        ?string $schoolId,
        string $profileId,
        string $version,
    ): array;
}
