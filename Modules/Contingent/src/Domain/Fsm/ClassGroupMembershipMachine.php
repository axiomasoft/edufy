<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\ClassTransfer\ClassGroupMembershipProcessHandler;
use Contingent\Domain\Fsm\Policies\CanManageClassGroupMembership;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class ClassGroupMembershipMachine
{
    public function __construct(
        private ClassGroupMembershipProcessHandler|Closure|null $handler = null,
        private CanManageClassGroupMembership|Closure|null $policy = null,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'class_transfer.assign_group', from: 'unassigned', to: 'assigned', guard: fn (...$arguments) => $this->handler()->canAssign(...$arguments), policy: fn (...$arguments) => $this->policy()->assign(...$arguments), action: fn (...$arguments) => $this->handler()->create(...$arguments));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'class_transfer.reassign_group', from: ['assigned'], to: 'assigned', guard: fn (...$arguments) => $this->handler()->canReassign(...$arguments), policy: fn (...$arguments) => $this->policy()->reassign(...$arguments), action: fn (...$arguments) => $this->handler()->reassignMembership(...$arguments)),
            new NamedTransition(name: 'class_transfer.unassign_group', from: ['assigned'], to: 'unassigned', guard: fn (...$arguments) => $this->handler()->canUnassign(...$arguments), policy: fn (...$arguments) => $this->policy()->unassign(...$arguments), action: fn (...$arguments) => $this->handler()->unassignMembership(...$arguments)),
        ];
    }

    private function handler(): ClassGroupMembershipProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.class_group_membership');
        $dependency = $this->handler;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ClassGroupMembershipProcessHandler::class));
    }

    private function policy(): CanManageClassGroupMembership
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.class_group_membership');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(CanManageClassGroupMembership::class));
    }
}
