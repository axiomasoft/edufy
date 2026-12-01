<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Clients\Commerce;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\WireConfigurationError;
use Illuminate\Support\Str;
use SensitiveParameter;
use Showcase\Application\Ports\Commerce\SchoolStorefrontPort;

final readonly class HttpSchoolStorefrontClient implements SchoolStorefrontPort
{
    /** @param Closure(): WireClient $client */
    public function __construct(
        private Closure $client,
        private TenantContext $tenant,
        private ?string $actorId,
        #[SensitiveParameter] private ?string $actorCredential,
    ) {}

    public function catalogForSchool(string $schoolId): ?array
    {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        if ($this->actorId === null || ! Str::isUuid($this->actorId) || $this->actorCredential === null || $this->actorCredential === '') {
            throw new CapabilityUnavailable('public.commerce.school_storefront', 'commerce', 'wire:actor_unconfigured');
        }
        try {
            $client = ($this->client)();
        } catch (WireConfigurationError) {
            throw new CapabilityUnavailable('public.commerce.school_storefront', 'commerce', 'wire:unconfigured');
        }
        $entitlements = $client->call('commerce.entitlements.check_many', [
            'actor_ref' => 'user:'.$this->actorId, 'beneficiary_ref' => 'school:'.$schoolId, 'school_id' => $schoolId,
            'service_contexts' => ['school_lesson'], 'feature_keys' => ['platform.school_portal'], 'include_wallets' => false,
        ], $this->context($schoolId, 'entitlements.check_many'));
        if (! $entitlements->ok() || $entitlements->pending()) {
            throw new CapabilityUnavailable('public.commerce.school_storefront', 'commerce', 'wire:entitlements_unavailable');
        }
        if (($entitlements->data['result']['features']['platform.school_portal']['outcome'] ?? null) !== 'allow') {
            return null;
        }

        $catalog = $client->call('commerce.storefront.catalog', [], $this->context($schoolId, 'storefront.catalog'));
        if (in_array($catalog->httpStatus, [403, 404], true)) {
            return null;
        }
        if (! $catalog->ok() || $catalog->pending()) {
            throw new CapabilityUnavailable('public.commerce.school_storefront', 'commerce', 'wire:catalog_unavailable');
        }

        return $catalog->data['result'];
    }

    private function context(string $schoolId, string $purpose): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'commerce', 'id' => $schoolId, 'purpose' => $purpose,
        ], actorCredential: $this->actorCredential);
    }
}
