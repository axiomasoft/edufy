<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\Leave\LeaveProcessHandler;
use Contingent\Domain\Fsm\Policies\LeavePolicy;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final readonly class LeaveEpisodeMachine
{
    public function __construct(private LeaveProcessHandler $actions, private LeavePolicy $policy) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'leave.open_episode', from: '[*]', to: 'open', guard: fn (): bool => true, policy: $this->policy->manage(...), action: $this->actions->openEpisode(...));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'leave.extend', from: ['open'], to: 'open', guard: fn (): bool => true, policy: $this->policy->manage(...), action: $this->actions->extendEpisode(...)),
            new NamedTransition(name: 'leave.close_episode', from: ['open'], to: 'closed', guard: fn (): bool => true, policy: $this->policy->manage(...), action: $this->actions->closeEpisode(...)),
        ];
    }
}
