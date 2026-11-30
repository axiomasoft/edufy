<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tenancy;

use Edufy\Kernel\Tenancy\TenantKey;
use InvalidArgumentException;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Data\ScopeDescriptor;

final readonly class EdufyScopedContextResolver implements ContextResolver
{
    public const NAMESPACES = ['school', 'ministry', 'club', 'person'];

    public function __construct(private string $serviceId, private string $storageBase) {}

    public static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[47][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $value) === 1;
    }

    public static function tenantKey(?IsolationIdentity $identity): TenantKey
    {
        if ($identity === null || ! in_array($identity->namespace, self::NAMESPACES, true) || ! self::isUuid($identity->id)) {
            throw new TenantFailure('denied');
        }

        return new TenantKey($identity->namespace, $identity->id);
    }

    public static function toDomainTenantRef(TenantKey $key): string
    {
        return $key->isPlatform() ? 'platform:installation' : $key->type.':'.strtolower($key->id);
    }

    public static function toVaulterHostUuid(TenantKey $key, string $platformTenantUuid): string
    {
        $uuid = strtolower($key->id ?? $platformTenantUuid);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            throw new InvalidArgumentException('edufy_invalid_host_uuid');
        }

        return $uuid;
    }

    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        if ($selection->mode === 'central') {
            return new ResolvedIsolation(ContextState::central(), new FacetBindings([]));
        }

        $key = self::tenantKey($selection->identity);
        $root = "{$this->storageBase}/tenants/{$key->type}/{$key->id}";
        $scope = new ScopeDescriptor("{$this->serviceId}:{$key->type}:{$key->id}:", "$root/durable", "$root/ephemeral", "$root/sessions");
        $isolation = new IsolationContext($selection->mode, $selection->identity, $selection->expectedProfile,
            $selection->expectedBinding ?? new BindingExpectation('edufy:scoped', '1', '1'), $selection->extensions);

        return new ResolvedIsolation(ContextState::active($isolation), new FacetBindings(['tenant:resource' => $scope]));
    }
}
