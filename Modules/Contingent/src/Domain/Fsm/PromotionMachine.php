<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\Promotion\PromotionProcessHandler;
use Contingent\Domain\Fsm\Guards\PromotionGuard;
use Contingent\Domain\Fsm\Policies\PromotionPolicy;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class PromotionMachine
{
    public function __construct(
        private PromotionProcessHandler|Closure|null $actions = null,
        private PromotionGuard|Closure|null $guard = null,
        private PromotionPolicy|Closure|null $policy = null,
    ) {}

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'promotion.promote', from: ['enrolled_current_year', 'promoted'], to: 'promoted', guard: fn (...$arguments) => $this->guard()->canPromote(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->promote(...$arguments)),
            new NamedTransition(name: 'promotion.retain', from: ['enrolled_current_year', 'promoted'], to: 'retained', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->retain(...$arguments)),
            new NamedTransition(name: 'promotion.graduate', from: ['enrolled_current_year', 'promoted'], to: 'graduated', guard: fn (...$arguments) => $this->guard()->canGraduate(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->graduate(...$arguments)),
            new NamedTransition(name: 'promotion.promote_conditionally', from: ['enrolled_current_year', 'promoted'], to: 'promoted_conditionally', guard: fn (...$arguments) => $this->guard()->canPromoteConditionally(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->promoteConditionally(...$arguments)),
            new NamedTransition(name: 'promotion.clear_debt', from: ['debt_liquidated'], to: 'promoted', guard: fn (...$arguments) => $this->guard()->canClearDebt(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->clearDebt(...$arguments)),
            new NamedTransition(name: 'promotion.reroute_after_debt', from: ['promoted_conditionally', 'debt_resolution_required'], to: 'promoted', guard: fn (...$arguments) => $this->guard()->canRerouteAfterDebt(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->rerouteAfterDebt(...$arguments)),
            new NamedTransition(name: 'promotion.retain_after_debt', from: ['promoted_conditionally', 'debt_resolution_required'], to: 'retained', guard: fn (...$arguments) => $this->guard()->canRetainAfterDebt(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->retainAfterDebt(...$arguments)),
        ];
    }

    private function actions(): PromotionProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.promotion');
        $dependency = $this->actions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PromotionProcessHandler::class));
    }

    private function guard(): PromotionGuard
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.promotion');
        $dependency = $this->guard;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PromotionGuard::class));
    }

    private function policy(): PromotionPolicy
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.promotion');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PromotionPolicy::class));
    }
}
