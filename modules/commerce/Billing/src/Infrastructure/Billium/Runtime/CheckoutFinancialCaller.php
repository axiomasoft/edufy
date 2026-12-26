<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Runtime;

use Billing\Infrastructure\Billium\Payments\EdufyExecutionReadiness;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Closure;
use DomainException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\Purpose;
use WeakMap;

final readonly class CheckoutFinancialCaller
{
    /** @var WeakMap<ContextState, Caller> */
    private WeakMap $callers;

    /**
     * @param  ?Closure(): Caller  $callerResolver  Optional override for isolated unit tests; production resolves CallerContext::class per frame.
     */
    public function __construct(
        private TenantRuntime $tenant,
        private ?Closure $callerResolver = null,
    ) {
        $this->callers = new WeakMap;
    }

    public function prepared(ContextState $frame): ?Caller
    {
        return $this->callers[$frame] ?? null;
    }

    public function run(Closure $operation): mixed
    {
        $seller = config('edufy-billing-host.execution.callback_seller') ?? config('edufy-billing-host.default_seller_ref');

        return $this->runForSeller((string) $seller, $operation, 'billing:checkout');
    }

    /**
     * Enter a seller-specific TenantRuntime frame and prepare an authenticated Caller at Tx0
     * so subsequent Billium storage transactions reuse the frame-keyed caller without calling
     * FinancialSessionAuthorityClient inside Tx1+ (B2).
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function runForSeller(string $sellerRef, Closure $operation, string $purpose = 'billing:billium-spi-worker'): mixed
    {
        $selection = EdufyExecutionReadiness::sellerSelection($sellerRef);

        return $this->tenant->run($selection, new Purpose($purpose), function (ContextState $frame) use ($sellerRef, $operation) {
            return $this->runPreparedInFrame($frame, $sellerRef, $operation);
        });
    }

    /**
     * Reuse or prepare the authenticated Caller for an already-active seller frame, or enter
     * a new seller frame when no frame is active. Rejects mismatched active seller frames.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function runOrVerifyForSeller(string $sellerRef, Closure $operation, string $purpose = 'billing:billium-spi-worker'): mixed
    {
        $state = $this->tenant->current();
        if ($state->kind === 'active' || $state->kind === 'central') {
            $activeSeller = $this->sellerFromState($state);
            if ($activeSeller !== $sellerRef) {
                throw new DomainException("Active tenant frame '{$activeSeller}' does not match worker seller '{$sellerRef}'.");
            }

            return $this->runPreparedInFrame($state, $sellerRef, $operation);
        }

        return $this->runForSeller($sellerRef, $operation, $purpose);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function runPreparedInFrame(ContextState $frame, string $sellerRef, Closure $operation): mixed
    {
        $existing = $this->callers[$frame] ?? null;
        if ($existing !== null) {
            if ($existing->sellerRef !== $sellerRef) {
                throw new DomainException("Prepared financial caller '{$existing->sellerRef}' does not match seller '{$sellerRef}'.");
            }

            return $operation();
        }

        $caller = $this->callerResolver !== null
            ? ($this->callerResolver)()
            : app(CallerContext::class)->current();
        if ($caller->sellerRef !== $sellerRef) {
            throw new DomainException("Authenticated financial caller '{$caller->sellerRef}' does not match seller '{$sellerRef}'.");
        }
        // Acquire authority before Billium opens a transaction and reuse it only in this frame.
        $this->callers[$frame] = $caller;
        try {
            return $operation();
        } finally {
            unset($this->callers[$frame]);
        }
    }

    private function sellerFromState(ContextState $state): string
    {
        if ($state->kind === 'central') {
            return function_exists('app') && app()->bound('config')
                ? (string) app('config')->get('edufy-billing-host.default_seller_ref', 'seller:edufy_platform')
                : 'seller:edufy_platform';
        }
        if ($state->kind === 'active') {
            $identity = $state->context?->identity ?? null;
            $ns = is_string($identity?->namespace ?? null) ? $identity->namespace : '';
            $id = is_string($identity?->id ?? null) ? $identity->id : '';

            return 'seller:'.$ns.':'.$id;
        }

        return '<none>';
    }
}
