<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Groups\Contracts\MembershipAdministration;
use SocKit\Groups\Data\MembershipCommand;
use SocKit\Operations\Data\OperationHandle;

final readonly class EdufySocKitMembershipAdmin implements MembershipAdministration
{
    public function __construct(private ActionAuthorizer $authorizer) {}

    public function capture(OperationHandle $handle, MembershipCommand $command): string
    {
        $this->authorizer->decide(new ActionRequest($handle->actor, 'groups.'.$command->action, $handle->surface, $command->group))->requireAllowed();

        return 'remote_school_role';
    }

    public function recheck(OperationHandle $handle, MembershipCommand $command, string $generation): AuthorizationDecision
    {
        return AuthorizationDecision::unknown('roles.local_fence_unavailable');
    }
}
