<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Platform\Contracts\LifecycleAuthorityPort;

final readonly class UnavailableLifecycleAuthority implements LifecycleAuthorityPort
{
    public function authorizeLifecycleSubmit(
        string $callerService,
        string $requestedBy,
        string $subjectUserId,
        string $purpose,
        ?string $schoolId,
        array $scope,
    ): array {
        throw new CapabilityUnavailable(
            'platform.lifecycle.authority',
            'identity',
            'ld1_lifecycle_requester_and_ack_authority_unavailable',
        );
    }

    public function authorizeLifecycleAck(
        string $callerService,
        string $owner,
        string $commandId,
        int $version,
    ): array {
        throw new CapabilityUnavailable(
            'platform.lifecycle.ack_authority',
            'identity',
            'ld1_lifecycle_requester_and_ack_authority_unavailable',
        );
    }

    public function dispatchRemoteOwnerCommand(
        string $owner,
        string $commandId,
        string $subjectUserId,
        int $version,
        array $scope,
    ): array {
        throw new CapabilityUnavailable(
            'platform.lifecycle.remote_dispatch',
            'platform',
            'ld3_lifecycle_remote_dispatch_unavailable',
        );
    }
}
