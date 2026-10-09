<?php

declare(strict_types=1);

namespace Identity\Application\Onboarding;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Identity\Application\Ports\Platform\SettingsPort;
use Identity\Contracts\OnboardingChannel;
use Identity\Contracts\OnboardingDecision;
use Identity\Contracts\SchoolOnboardingService;
use Identity\Domain\Models\ParentLink;
use InvalidArgumentException;
use LogicException;

final readonly class SettingsSchoolOnboardingService implements SchoolOnboardingService
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private SettingsPort|Closure|null $settings = null,
        private TenantContext|Closure|null $tenant = null,
    ) {}

    public function choosePath(string $schoolId, OnboardingChannel $channel): OnboardingDecision
    {
        ServiceCatalog::requireCapability('identity.school_onboarding');

        $this->tenant()->assertSchool($schoolId);
        $mode = $this->settings()->resolve(key: 'idt.child_account_creation_mode', scopeIds: ['school' => $schoolId]);

        if (! is_string($mode) || ! in_array($mode, ['admin_only', 'parent_self_service', 'hybrid'], true)) {
            throw new InvalidArgumentException('child-account-creation-mode-invalid');
        }

        $allowed = match ($mode) {
            'admin_only' => $channel === OnboardingChannel::SchoolAdmin,
            'parent_self_service' => $channel === OnboardingChannel::ParentSelfService,
            'hybrid' => true,
        };

        if (! $allowed) {
            throw new LogicException("onboarding-channel-not-allowed-for-{$mode}");
        }

        return new OnboardingDecision(
            mode: $mode,
            channel: $channel,
            schoolCreatesChildAccount: $channel === OnboardingChannel::SchoolAdmin,
            invitesParent: $channel === OnboardingChannel::ParentSelfService,
            requiresParentLink: $channel === OnboardingChannel::ParentSelfService,
        );
    }

    public function linkParent(string $schoolId, string $parentId, string $studentId): OnboardingDecision
    {
        ServiceCatalog::requireCapability('identity.school_onboarding');

        $decision = $this->choosePath(schoolId: $schoolId, channel: OnboardingChannel::ParentSelfService);

        ParentLink::query()->firstOrCreate(
            attributes: ['parent_id' => $parentId, 'student_id' => $studentId],
            values: ['relation' => 'parent', 'consent_given' => false, 'is_primary' => true],
        );

        return $decision;
    }

    private function settings(): SettingsPort
    {
        $dependency = $this->settings;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SettingsPort::class));
    }

    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }
}
