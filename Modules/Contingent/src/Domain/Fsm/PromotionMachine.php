<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\Promotion\PromotionProcessHandler;
use Contingent\Domain\Fsm\Guards\PromotionGuard;
use Contingent\Domain\Fsm\Policies\PromotionPolicy;
use Platform\Contracts\NamedTransition;

final readonly class PromotionMachine
{
    public function __construct(
        private PromotionProcessHandler $actions,
        private PromotionGuard $guard,
        private PromotionPolicy $policy,
    ) {}

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'promotion.promote', from: ['enrolled_current_year', 'promoted'], to: 'promoted', guard: $this->guard->canPromote(...), policy: $this->policy->manage(...), action: $this->actions->promote(...)),
            new NamedTransition(name: 'promotion.retain', from: ['enrolled_current_year', 'promoted'], to: 'retained', guard: fn (): bool => true, policy: $this->policy->manage(...), action: $this->actions->retain(...)),
            new NamedTransition(name: 'promotion.graduate', from: ['enrolled_current_year', 'promoted'], to: 'graduated', guard: $this->guard->canGraduate(...), policy: $this->policy->manage(...), action: $this->actions->graduate(...)),
            new NamedTransition(name: 'promotion.promote_conditionally', from: ['enrolled_current_year', 'promoted'], to: 'promoted_conditionally', guard: $this->guard->canPromoteConditionally(...), policy: $this->policy->manage(...), action: $this->actions->promoteConditionally(...)),
            new NamedTransition(name: 'promotion.clear_debt', from: ['debt_liquidated'], to: 'promoted', guard: $this->guard->canClearDebt(...), policy: $this->policy->manage(...), action: $this->actions->clearDebt(...)),
            new NamedTransition(name: 'promotion.reroute_after_debt', from: ['promoted_conditionally', 'debt_resolution_required'], to: 'promoted', guard: $this->guard->canRerouteAfterDebt(...), policy: $this->policy->manage(...), action: $this->actions->rerouteAfterDebt(...)),
            new NamedTransition(name: 'promotion.retain_after_debt', from: ['promoted_conditionally', 'debt_resolution_required'], to: 'retained', guard: $this->guard->canRetainAfterDebt(...), policy: $this->policy->manage(...), action: $this->actions->retainAfterDebt(...)),
        ];
    }
}
