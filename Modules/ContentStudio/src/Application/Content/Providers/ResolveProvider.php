<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Providers;

use ContentStudio\Contracts\ProviderDescriptor;
use ContentStudio\Contracts\ProviderDispatchDenyReason;
use ContentStudio\Contracts\ProviderGateDecision;
use ContentStudio\Contracts\TtsAdapter;
use ContentStudio\Contracts\VideoGenAdapter;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Infrastructure\Providers\ProviderRegistry;
use Platform\Contracts\SettingsPort;

final readonly class ResolveProvider
{
    public function __construct(
        private ProviderRegistry $registry,
        private SettingsPort $settings,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function resolveDescriptor(VidJobType $jobType, array $scopeIds): ProviderGateDecision|ProviderDescriptor
    {
        $settingKey = match ($jobType) {
            VidJobType::VideoGen => 'content.default_video_provider',
            VidJobType::Tts => 'content.default_tts_provider',
            default => null,
        };

        if ($settingKey === null) {
            return ProviderGateDecision::deny(
                reason: ProviderDispatchDenyReason::ProviderNotConfigured,
                message: "Тип джобы {$jobType->value} не использует внешний провайдер.",
            );
        }

        $adapterName = $this->settings->resolve(key: $settingKey, scopeIds: $scopeIds);
        if (! is_string($adapterName) || $adapterName === '') {
            return ProviderGateDecision::deny(
                reason: ProviderDispatchDenyReason::ProviderNotConfigured,
                message: "Провайдер не сконфигурирован ({$settingKey} пуст).",
            );
        }

        try {
            $descriptor = match ($jobType) {
                VidJobType::VideoGen => $this->registry->video(adapterName: $adapterName)->descriptor(),
                VidJobType::Tts => $this->registry->tts(adapterName: $adapterName)->descriptor(),
            };
        } catch (\LogicException) {
            return ProviderGateDecision::deny(
                reason: ProviderDispatchDenyReason::ProviderNotConfigured,
                message: "Адаптер {$adapterName} не зарегистрирован.",
            );
        }

        return $descriptor;
    }

    public function video(string $adapterName): VideoGenAdapter
    {
        return $this->registry->video(adapterName: $adapterName);
    }

    public function tts(string $adapterName): TtsAdapter
    {
        return $this->registry->tts(adapterName: $adapterName);
    }
}
