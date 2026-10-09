<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\Leave\LeaveProcessHandler;
use Contingent\Domain\Fsm\Policies\LeavePolicy;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class LeaveEpisodeMachine
{
    public function __construct(
        private LeaveProcessHandler|Closure|null $actions = null,
        private LeavePolicy|Closure|null $policy = null,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'leave.open_episode', from: '[*]', to: 'open', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->openEpisode(...$arguments));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'leave.extend', from: ['open'], to: 'open', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->extendEpisode(...$arguments)),
            new NamedTransition(name: 'leave.close_episode', from: ['open'], to: 'closed', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->closeEpisode(...$arguments)),
        ];
    }

    private function actions(): LeaveProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.leave_episode');
        $dependency = $this->actions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(LeaveProcessHandler::class));
    }

    private function policy(): LeavePolicy
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.leave_episode');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(LeavePolicy::class));
    }
}
