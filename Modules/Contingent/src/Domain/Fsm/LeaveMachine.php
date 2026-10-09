<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\Leave\LeaveProcessHandler;
use Contingent\Domain\Fsm\Guards\LeaveGuard;
use Contingent\Domain\Fsm\Policies\LeavePolicy;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class LeaveMachine
{
    public function __construct(
        private LeaveProcessHandler|Closure|null $actions = null,
        private LeaveGuard|Closure|null $guard = null,
        private LeavePolicy|Closure|null $policy = null,
    ) {}

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'leave.grant', from: ['active'], to: 'academic_leave', guard: fn (...$arguments) => $this->guard()->canGrant(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->grantAction(...$arguments)),
            new NamedTransition(name: 'leave.return', from: ['academic_leave'], to: 'active', guard: fn (...$arguments) => $this->guard()->canReturn(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->returnAction(...$arguments)),
        ];
    }

    private function actions(): LeaveProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.leave');
        $dependency = $this->actions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(LeaveProcessHandler::class));
    }

    private function guard(): LeaveGuard
    {
        $dependency = $this->guard;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(LeaveGuard::class));
    }

    private function policy(): LeavePolicy
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.leave');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(LeavePolicy::class));
    }
}
