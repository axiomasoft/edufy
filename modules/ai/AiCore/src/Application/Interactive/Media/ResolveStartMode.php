<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Media;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Application\Ports\Platform\SettingsPort;

final readonly class ResolveStartMode
{
    public function __construct(
        private InteractiveConsentGate|false|null $consentGate = null,
        private AvatarAdapterCatalog|false|null $avatars = null,
        private SettingsPort|false|null $settings = null,
        private LibrarySegmentPort|false|null $library = null,
    ) {}

    public function execute(string $studentId, string $schoolId, ?string $topicId): RealtimeMediaMode
    {
        $consentCeiling = $this->consentCeiling(studentId: $studentId, schoolId: $schoolId);
        $adapterCeiling = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->avatars, \AiCore\Contracts\AvatarAdapterCatalog::class)->available()
            ? RealtimeMediaMode::Hybrid
            : RealtimeMediaMode::LibraryAssist;
        $requested = $this->requestedVariant(schoolId: $schoolId);
        $start = $requested->lowest($consentCeiling)->lowest($adapterCeiling);

        if ($start === RealtimeMediaMode::LibraryAssist && ! $this->hasSegment(topicId: $topicId)) {
            return RealtimeMediaMode::AudioOnly;
        }

        return $start;
    }

    public function consentCeiling(string $studentId, string $schoolId): RealtimeMediaMode
    {
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->consentGate, \AiCore\Application\Interactive\Consent\InteractiveConsentGate::class)->maximumMode(studentId: $studentId, schoolId: $schoolId);
    }

    private function requestedVariant(string $schoolId): RealtimeMediaMode
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.media.resolvestartmode.requestedVariant');
        $value = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(
            key: 'realtime_tutor.default_variant',
            scopeIds: ['school' => $schoolId],
        );

        return is_string($value)
            ? (RealtimeMediaMode::tryFrom($value) ?? RealtimeMediaMode::AudioOnly)
            : RealtimeMediaMode::AudioOnly;
    }

    private function hasSegment(?string $topicId): bool
    {
        return $topicId !== null && \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->library, \AiCore\Contracts\LibrarySegmentPort::class)->resolveForTopic(topicId: $topicId) !== null;
    }
}
