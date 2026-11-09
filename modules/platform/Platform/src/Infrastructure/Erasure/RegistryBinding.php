<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Erasure;

use Edufy\Kernel\KernelServiceProvider;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Wire\Contracts\ContractCatalog;
use LogicException;
use Platform\Contracts\DataLifecycleRegistry;

final readonly class RegistryBinding
{
    public function __construct(private DataLifecycleRegistry $registry, private ContractCatalog $contracts) {}

    public function register(): void
    {
        $file = $this->contracts->contractsDir.'/platform/platform/v1/lifecycle.json';
        if (! is_file($file)) {
            throw new LogicException('Platform lifecycle catalog is missing from the release.');
        }
        $catalog = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($catalog) || ($catalog['service'] ?? null) !== 'platform'
            || ! is_array($catalog['policies'] ?? null) || ! array_is_list($catalog['policies'])
            || ! is_array($catalog['erasure'] ?? null) || ! array_is_list($catalog['erasure'])) {
            throw new LogicException('Invalid Platform lifecycle catalog.');
        }
        // Validate every descriptor under the existing local-class guards before registering any effect.
        // Policies precede erasure declarations, preserving policies_present_at_registration semantics.
        $validated = new LocalLifecycleRegistry(KernelServiceProvider::allowsClass());
        foreach ($catalog['policies'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['model'] ?? null) || ! is_string($entry['policy'] ?? null)) {
                throw new LogicException('Invalid Platform lifecycle policy.');
            }
            $validated->register(model: $entry['model'], policy: $entry['policy']);
        }
        foreach ($catalog['erasure'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['contour'] ?? null) || ! is_string($entry['handler'] ?? null)
                || ! is_array($entry['models'] ?? null) || ! array_is_list($entry['models'])
                || count(array_filter($entry['models'], is_string(...))) !== count($entry['models'])
                || ! array_key_exists('retention_basis', $entry) || ($entry['retention_basis'] !== null && ! is_string($entry['retention_basis']))) {
                throw new LogicException('Invalid Platform erasure declaration.');
            }
            $validated->registerErasure(contour: $entry['contour'], handler: $entry['handler'], models: $entry['models'], retentionBasis: $entry['retention_basis']);
        }
        foreach ($validated->snapshot()['policies'] as $model => $policy) {
            $this->registry->register(model: $model, policy: $policy);
        }
        foreach ($validated->snapshot()['erasures'] as $contour => $entry) {
            $this->registry->registerErasure(contour: $contour, handler: $entry['handler'], models: $entry['models'], retentionBasis: $entry['retention_basis']);
        }
    }
}
