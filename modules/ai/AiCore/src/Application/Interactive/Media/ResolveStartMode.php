<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Media;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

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
        $adapterCeiling = RuntimeOwnerAdmission::resolveCollaborator($this->avatars, AvatarAdapterCatalog::class)->available()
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
        return RuntimeOwnerAdmission::resolveCollaborator($this->consentGate, InteractiveConsentGate::class)->maximumMode(studentId: $studentId, schoolId: $schoolId);
    }

    private function requestedVariant(string $schoolId): RealtimeMediaMode
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.media.resolvestartmode.requestedVariant', 'ai');
        $value = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
            key: 'realtime_tutor.default_variant',
            scopeIds: ['school' => $schoolId],
        );

        return is_string($value)
            ? (RealtimeMediaMode::tryFrom($value) ?? RealtimeMediaMode::AudioOnly)
            : RealtimeMediaMode::AudioOnly;
    }

    private function hasSegment(?string $topicId): bool
    {
        return $topicId !== null && RuntimeOwnerAdmission::resolveCollaborator($this->library, LibrarySegmentPort::class)->resolveForTopic(topicId: $topicId) !== null;
    }
}
