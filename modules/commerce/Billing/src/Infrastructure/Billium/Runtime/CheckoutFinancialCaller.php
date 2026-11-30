<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Runtime;

use Billing\Infrastructure\Billium\Payments\EdufyExecutionReadiness;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Closure;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\{ContextState, Purpose};
use WeakMap;

final readonly class CheckoutFinancialCaller
{
    /** @var WeakMap<ContextState, Caller> */
    private WeakMap $callers;

    public function __construct(private TenantRuntime $tenant)
    {
        $this->callers = new WeakMap;
    }

    public function prepared(ContextState $frame): ?Caller
    {
        return $this->callers[$frame] ?? null;
    }

    public function run(Closure $operation): mixed
    {
        $seller = config('edufy-billing-host.execution.callback_seller') ?? config('edufy-billing-host.default_seller_ref');
        $selection = EdufyExecutionReadiness::sellerSelection($seller);
        return $this->tenant->run($selection, new Purpose('billing:checkout'), function (ContextState $frame) use ($operation) {
            // Acquire authority before Billium opens a transaction and reuse it only in this frame.
            $this->callers[$frame] = app(CallerContext::class)->current();
            try {
                return $operation();
            } finally {
                unset($this->callers[$frame]);
            }
        });
    }
}
