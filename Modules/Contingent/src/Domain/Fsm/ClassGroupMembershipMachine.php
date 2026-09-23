<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\ClassTransfer\ClassGroupMembershipProcessHandler;
use Contingent\Domain\Fsm\Policies\CanManageClassGroupMembership;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final readonly class ClassGroupMembershipMachine
{
    public function __construct(private ClassGroupMembershipProcessHandler $handler, private CanManageClassGroupMembership $policy) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'class_transfer.assign_group', from: 'unassigned', to: 'assigned', guard: $this->handler->canAssign(...), policy: $this->policy->assign(...), action: $this->handler->create(...));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'class_transfer.reassign_group', from: ['assigned'], to: 'assigned', guard: $this->handler->canReassign(...), policy: $this->policy->reassign(...), action: $this->handler->reassignMembership(...)),
            new NamedTransition(name: 'class_transfer.unassign_group', from: ['assigned'], to: 'unassigned', guard: $this->handler->canUnassign(...), policy: $this->policy->unassign(...), action: $this->handler->unassignMembership(...)),
        ];
    }
}
