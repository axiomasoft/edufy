<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Social\Application\Groups\GroupMembershipGate;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Groups\Contracts\MembershipConsent;
use SocKit\Groups\Data\ConsentDecision;
use SocKit\Groups\Data\MembershipActivation;
use SocKit\Operations\Data\OperationHandle;

final readonly class EdufySocKitMembershipConsent implements MembershipConsent
{
    public function __construct(private GroupMembershipGate $gate, private EdufySocKitSurfaceFence $surfaceFence) {}

    public function assess(OperationHandle $handle, MembershipActivation $activation): ConsentDecision
    {
        SocKitWireBoundary::outsideTransaction();
        if ($activation->subject->type !== 'account' || $handle->surface->host->type !== 'school'
            || $handle->actor->installation->id !== $handle->surface->host->value) {
            return new ConsentDecision(AuthorizationDecision::deny('consent.unknown_subject'), 'denied');
        }
        $generation = $this->surfaceFence->capture($handle, $activation);
        $this->gate->authorizeJoin($activation->subject->id, $handle->surface->host->value);

        return new ConsentDecision(AuthorizationDecision::allow('consent.subject_checked'), $generation);
    }

    public function recheck(OperationHandle $handle, MembershipActivation $activation, ConsentDecision $captured): AuthorizationDecision
    {
        return $captured->decision->isAllowed()
            ? $this->surfaceFence->recheck($handle, $activation, $captured->generation)
            : $captured->decision;
    }
}
