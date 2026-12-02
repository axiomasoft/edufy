<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use Contingent\Application\Enrollment\ActivateEnrollment;
use Contingent\Domain\Fsm\Guards\CanActivateEnrollment;
use Contingent\Domain\Fsm\Policies\CanEnrollStudent;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Runtime\ServiceCatalog;

final readonly class EnrollmentMachine
{
    public function __construct(
        private CanActivateEnrollment|Closure|null $guard = null,
        private CanEnrollStudent|Closure|null $policy = null,
        private ActivateEnrollment|Closure|null $action = null,
    ) {}

    public function transition(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'enrollment.activate',
            from: 'approved',
            to: 'enrolled',
            guard: fn (...$arguments) => $this->guard()->check(...$arguments),
            policy: fn (...$arguments) => $this->policy()->check(...$arguments),
            action: fn (...$arguments) => $this->action()->persistEnrollment(...$arguments),
        );
    }

    private function guard(): CanActivateEnrollment
    {
        ServiceCatalog::requireCapability('school.contingent.enrollment');
        $dependency = $this->guard;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(CanActivateEnrollment::class));
    }

    private function policy(): CanEnrollStudent
    {
        ServiceCatalog::requireCapability('school.contingent.enrollment');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(CanEnrollStudent::class));
    }

    private function action(): ActivateEnrollment
    {
        ServiceCatalog::requireCapability('school.contingent.enrollment');
        $dependency = $this->action;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ActivateEnrollment::class));
    }
}
