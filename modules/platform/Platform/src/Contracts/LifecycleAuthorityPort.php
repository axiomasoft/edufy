<?php

declare(strict_types=1);

namespace Platform\Contracts;

/**
 * LD1–LD3: External azguard requester authority, ACK caller==owner binding, and remote command dispatch port (I23).
 */
interface LifecycleAuthorityPort
{
    /**
     * @param  array<string, mixed>  $scope
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     authority_revision: int
     * }
     */
    public function authorizeLifecycleSubmit(
        string $callerService,
        string $requestedBy,
        string $subjectUserId,
        string $purpose,
        ?string $schoolId,
        array $scope,
    ): array;

    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string
     * }
     */
    public function authorizeLifecycleAck(
        string $callerService,
        string $owner,
        string $commandId,
        int $version,
    ): array;

    /**
     * @param  array<string, mixed>  $scope
     * @return array{
     *     outcome: 'accepted'|'timeout'|'failed',
     *     reason: ?string
     * }
     */
    public function dispatchRemoteOwnerCommand(
        string $owner,
        string $commandId,
        string $subjectUserId,
        int $version,
        array $scope,
    ): array;
}
