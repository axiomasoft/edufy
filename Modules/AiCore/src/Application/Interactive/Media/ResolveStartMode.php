<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Media;

use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Contracts\LibrarySegmentPort;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Platform\Contracts\SettingsPort;

final readonly class ResolveStartMode
{
    public function __construct(
        private ConsentService $consents,
        private AvatarAdapterCatalog $avatars,
        private SettingsPort $settings,
        private LibrarySegmentPort $library,
    ) {}

    public function execute(string $studentId, string $schoolId, ?string $topicId): RealtimeMediaMode
    {
        $consentCeiling = $this->consentCeiling(studentId: $studentId, schoolId: $schoolId);
        $adapterCeiling = $this->avatars->available()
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
        $consent = $this->consents->current(
            studentId: $studentId,
            type: 'ai_video_biometric',
            scope: ConsentScope::School,
            schoolId: $schoolId,
        );

        return $consent !== null && $consent->granted
            ? RealtimeMediaMode::Hybrid
            : RealtimeMediaMode::LibraryAssist;
    }

    private function requestedVariant(string $schoolId): RealtimeMediaMode
    {
        $value = $this->settings->resolve(
            key: 'realtime_tutor.default_variant',
            scopeIds: ['school' => $schoolId],
        );

        return is_string($value)
            ? (RealtimeMediaMode::tryFrom($value) ?? RealtimeMediaMode::AudioOnly)
            : RealtimeMediaMode::AudioOnly;
    }

    private function hasSegment(?string $topicId): bool
    {
        return $topicId !== null && $this->library->resolveForTopic(topicId: $topicId) !== null;
    }
}
