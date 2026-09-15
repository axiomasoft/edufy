<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\EducationForm\EducationFormProcessHandler;
use Contingent\Domain\Fsm\Guards\FormGuard;
use Contingent\Domain\Fsm\Policies\FormPolicy;
use Platform\Contracts\NamedTransition;

final readonly class EducationFormMachine
{
    public function __construct(
        private EducationFormProcessHandler $actions,
        private FormGuard $guard,
        private FormPolicy $policy,
    ) {}

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'form.change', from: ['full_time', 'part_time', 'distance'], to: fn (array $subject, array $payload): mixed => $payload['education_form'] ?? null, guard: $this->guard->canChange(...), policy: $this->policy->manage(...), action: $this->actions->change(...)),
            new NamedTransition(name: 'form.switch_to_alternative', from: ['full_time', 'part_time', 'distance'], to: fn (array $subject, array $payload): mixed => $payload['education_form'] ?? null, guard: $this->guard->canSwitchToAlternative(...), policy: $this->policy->manage(...), action: $this->actions->alternative(...)),
            new NamedTransition(name: 'form.return_to_regular', from: ['family', 'self_education'], to: 'full_time', guard: $this->guard->canReturnToRegular(...), policy: $this->policy->manage(...), action: $this->actions->regular(...)),
        ];
    }
}
