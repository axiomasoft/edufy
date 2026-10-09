<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\EducationForm\EducationFormProcessHandler;
use Contingent\Domain\Fsm\Guards\FormGuard;
use Contingent\Domain\Fsm\Policies\FormPolicy;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class EducationFormMachine
{
    public function __construct(
        private EducationFormProcessHandler|Closure|null $actions = null,
        private FormGuard|Closure|null $guard = null,
        private FormPolicy|Closure|null $policy = null,
    ) {}

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'form.change', from: ['full_time', 'part_time', 'distance'], to: fn (array $subject, array $payload): mixed => $payload['education_form'] ?? null, guard: fn (...$arguments) => $this->guard()->canChange(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->change(...$arguments)),
            new NamedTransition(name: 'form.switch_to_alternative', from: ['full_time', 'part_time', 'distance'], to: fn (array $subject, array $payload): mixed => $payload['education_form'] ?? null, guard: fn (...$arguments) => $this->guard()->canSwitchToAlternative(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->alternative(...$arguments)),
            new NamedTransition(name: 'form.return_to_regular', from: ['family', 'self_education'], to: 'full_time', guard: fn (...$arguments) => $this->guard()->canReturnToRegular(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->regular(...$arguments)),
        ];
    }

    private function actions(): EducationFormProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.education_form');
        $dependency = $this->actions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(EducationFormProcessHandler::class));
    }

    private function guard(): FormGuard
    {
        $dependency = $this->guard;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(FormGuard::class));
    }

    private function policy(): FormPolicy
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.education_form');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(FormPolicy::class));
    }
}
