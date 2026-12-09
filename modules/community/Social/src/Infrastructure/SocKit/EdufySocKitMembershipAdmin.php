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
    public function __construct(private ActionAuthorizer $authorizer, private EdufySocKitSurfaceFence $surfaceFence) {}

    public function capture(OperationHandle $handle, MembershipCommand $command): string
    {
        $generation = $this->surfaceFence->capture($handle, $command);
        $this->authorizer->decide(new ActionRequest($handle->actor, 'groups.'.$command->action, $handle->surface, $command->group))->requireAllowed();

        return $generation;
    }

    public function recheck(OperationHandle $handle, MembershipCommand $command, string $generation): AuthorizationDecision
    {
        return $this->surfaceFence->recheck($handle, $command, $generation);
    }
}
