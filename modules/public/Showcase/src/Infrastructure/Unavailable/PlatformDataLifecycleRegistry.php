<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Platform\DataLifecycleRegistry;

/** A2.5: platform capability is not available in the public service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformDataLifecycleRegistry implements DataLifecycleRegistry
{
    public function register(string $model, string $policy): void
    {
        throw new CapabilityUnavailable('public.platform.data_lifecycle_registry.register', 'platform', 'pending:public.platform.data_lifecycle_registry.register');
    }

    public function policyFor(string $model): RetentionPolicy
    {
        throw new CapabilityUnavailable('public.platform.data_lifecycle_registry.policyFor', 'platform', 'pending:public.platform.data_lifecycle_registry.policyFor');
    }

    public function policies(): array
    {
        throw new CapabilityUnavailable('public.platform.data_lifecycle_registry.policies', 'platform', 'pending:public.platform.data_lifecycle_registry.policies');
    }

    public function registerErasure(string $contour, string $handler, array $models, ?string $retentionBasis = null): void
    {
        throw new CapabilityUnavailable('public.platform.data_lifecycle_registry.registerErasure', 'platform', 'pending:public.platform.data_lifecycle_registry.registerErasure');
    }

    public function erasureHandlers(): array
    {
        throw new CapabilityUnavailable('public.platform.data_lifecycle_registry.erasureHandlers', 'platform', 'pending:public.platform.data_lifecycle_registry.erasureHandlers');
    }

    public function erasureFor(string $model): ErasureHandler
    {
        throw new CapabilityUnavailable('public.platform.data_lifecycle_registry.erasureFor', 'platform', 'pending:public.platform.data_lifecycle_registry.erasureFor');
    }

    public function forEachContext(callable $operation): void
    {
        throw new CapabilityUnavailable('public.platform.data_lifecycle_registry.forEachContext', 'platform', 'pending:public.platform.data_lifecycle_registry.forEachContext');
    }
}
