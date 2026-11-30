<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Operations\Contracts\MissingReceiptPolicy;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\Data\CommandNamespace;

final readonly class EdufySocKitMissingReceiptPolicy implements MissingReceiptPolicy
{
    public function __construct(private ActionAuthorizer $authorizer) {}

    public function decide(OperationHandle $handle, CommandNamespace $namespace): AuthorizationDecision
    {
        if ($namespace->integration !== 'edufy.social' || ! $namespace->panel->equals($handle->surface->panel)
            || ! $namespace->installation->equals($handle->actor->installation)
            || ! in_array($namespace->commandType, ['posts.create', 'posts.edit', 'posts.hide', 'posts.restore', 'groups.join', 'groups.leave'], true)) {
            return AuthorizationDecision::deny('receipt.unknown_namespace');
        }

        return $this->authorizer->decide(new ActionRequest($handle->actor, $namespace->commandType, $handle->surface));
    }
}
