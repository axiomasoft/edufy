<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\Leave\LeaveProcessHandler;
use Contingent\Domain\Fsm\Guards\LeaveGuard;
use Contingent\Domain\Fsm\Policies\LeavePolicy;
use Platform\Contracts\NamedTransition;

final readonly class LeaveMachine
{
    public function __construct(private LeaveProcessHandler $actions, private LeaveGuard $guard, private LeavePolicy $policy) {}

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'leave.grant', from: ['active'], to: 'academic_leave', guard: $this->guard->canGrant(...), policy: $this->policy->manage(...), action: $this->actions->grantAction(...)),
            new NamedTransition(name: 'leave.return', from: ['academic_leave'], to: 'active', guard: $this->guard->canReturn(...), policy: $this->policy->manage(...), action: $this->actions->returnAction(...)),
        ];
    }
}
