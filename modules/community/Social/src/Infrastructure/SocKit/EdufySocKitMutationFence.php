<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Operations\Contracts\MutationAuthorityFence;
use SocKit\Operations\Data\MutationRequest;
use SocKit\Operations\Data\OperationHandle;

final class EdufySocKitMutationFence implements MutationAuthorityFence
{
    public function capture(OperationHandle $handle, MutationRequest $request): string
    {
        // School roles, consent and media grants are remote. Their providers expose no
        // revocation generation that a Community transaction can lock.
        return 'remote_authority_unfenced';
    }

    public function recheck(OperationHandle $handle, MutationRequest $request, string $generation): AuthorizationDecision
    {
        return AuthorizationDecision::unknown('authority.local_fence_unavailable');
    }
}
