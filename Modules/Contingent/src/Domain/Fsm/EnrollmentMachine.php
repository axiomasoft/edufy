<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\Enrollment\ActivateEnrollment;
use Contingent\Domain\Fsm\Guards\CanActivateEnrollment;
use Contingent\Domain\Fsm\Policies\CanEnrollStudent;
use Platform\Contracts\NamedCreationTransition;

final readonly class EnrollmentMachine
{
    public function __construct(private CanActivateEnrollment $guard, private CanEnrollStudent $policy, private ActivateEnrollment $action) {}

    public function transition(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'enrollment.activate',
            from: 'approved',
            to: 'enrolled',
            guard: $this->guard->check(...),
            policy: $this->policy->check(...),
            action: $this->action->persist(...),
        );
    }
}
