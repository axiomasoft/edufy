<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Operations\Contracts\MutationAuthorityFence;
use SocKit\Operations\Data\MutationRequest;
use SocKit\Operations\Data\OperationHandle;

final readonly class EdufySocKitMutationFence implements MutationAuthorityFence
{
    public function __construct(private EdufySocKitSurfaceFence $surfaceFence) {}

    public function capture(OperationHandle $handle, MutationRequest $request): string
    {
        return $this->surfaceFence->capture($handle, $request);
    }

    public function recheck(OperationHandle $handle, MutationRequest $request, string $generation): AuthorizationDecision
    {
        if (! $request->subject->surface->equals($handle->surface) || ! $request->subject->installation->equals($handle->actor->installation)) {
            return AuthorizationDecision::deny('authority.subject_mismatch');
        }
        if (! $request->safety->isAllowed()) {
            return $request->safety;
        }

        return $this->surfaceFence->recheck($handle, $request, $generation);
    }
}
