<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Providers;

use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Contracts\ProviderDescriptor;
use ContentStudio\Contracts\ProviderDispatchDenyReason;
use ContentStudio\Contracts\ProviderGateDecision;
use ContentStudio\Contracts\ProviderResidency;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class CrossBorderTransferGate
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function authorize(ProviderDescriptor $descriptor, array $scopeIds): ProviderGateDecision
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.providers.crossbordertransfergate.authorize', 'content');
        if ($descriptor->residency !== ProviderResidency::Foreign) {
            return ProviderGateDecision::allow();
        }

        $allowed = (bool) RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
            key: 'content.allow_cross_border_generation',
            scopeIds: $scopeIds,
        );

        if ($allowed) {
            return ProviderGateDecision::allow();
        }

        return ProviderGateDecision::deny(
            reason: ProviderDispatchDenyReason::CrossBorderBlocked,
            message: 'Трансграничная генерация отключена: content.allow_cross_border_generation=false.',
        );
    }
}
