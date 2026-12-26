<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Runtime;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Exceptions\Context\ScopeRequired;

final readonly class EdufyCallerContext implements CallerContext
{
    public function __construct(
        private TenantRuntime $tenant,
        private EdufyFinancialAuthorityEvidence $evidence,
        private CheckoutFinancialCaller $checkout,
    ) {}

    public function current(): Caller
    {
        $state = $this->tenant->current();
        $prepared = $this->checkout->prepared($state);
        if ($prepared !== null) {
            return $prepared;
        }
        $seller = match ($state->kind) {
            'active' => $this->tenantSeller(new TenantKey($state->context->identity->namespace, $state->context->identity->id)),
            'central' => config('edufy-billing-host.default_seller_ref'),
            default => throw new ScopeRequired,
        };

        return $this->authenticated($seller);
    }

    public function relayCaller(): Caller
    {
        $seller = config('edufy-billing-host.financial_session_authority.relay_seller_ref');
        if (! app()->runningInConsole() || ! is_string($seller) || $seller === '') {
            throw new LogicException('Billium relay requires an explicit worker seller');
        }

        return $this->authenticated($seller, true);
    }

    private function authenticated(string $seller, bool $relay = false): Caller
    {
        $installation = config('billium.installation_ref');
        $environment = config('edufy-billing-host.environment');
        $actor = app()->runningInConsole() ? config('edufy-billing-host.financial_session_authority.actor_ref') : auth()->id();
        $actor = (string) ($actor ?? throw new LogicException('Billium requires an authenticated actor'));
        $claims = $this->evidence->prepare($installation, $seller, $environment, $actor);
        if ($relay && ! in_array('billium.outbox.relay', $claims['permissions'] ?? [], true)) {
            throw new LogicException('Financial lease does not authorize this relay');
        }

        return new Caller($seller, $environment, $installation, $actor, $claims['sourceAuthorities'] ?? [],
            $claims['intentOwnerNamespaces'] ?? [], $claims['permissions'] ?? []);
    }

    private function tenantSeller(TenantKey $key): string
    {
        if (! in_array($key->type, ['school', 'ministry'], true)) {
            throw new LogicException('Unsupported Billium seller context');
        }

        return 'seller:'.$key->type.':'.$key->id;
    }
}
