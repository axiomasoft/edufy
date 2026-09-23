<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use Identity\Contracts\ConsentRecord;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Contracts\StudentAgeReader;
use Platform\Contracts\TenantContext;

/**
 * Потолок медиа-режима и право дать согласие.
 * Порог самостоятельного согласия — параметр. null означает только законного представителя.
 * Числовой возраст в условиях не задаётся: его приносит вердикт владельца (OQ-3).
 */
final readonly class ResolveConsentCeiling
{
    public const string BIOMETRIC_TYPE = 'ai_video_biometric';

    public const string VOICE_TYPE = 'voice_processing';

    public function __construct(
        private ConsentService $consents,
        private TenantContext $tenant,
        private StudentAgeReader $ages,
    ) {}

    public function maximum(string $studentId, ?int $selfConsentAgeThreshold = null): RealtimeMediaMode
    {
        $consent = $this->platform(studentId: $studentId, type: self::BIOMETRIC_TYPE);
        if ($consent === null || ! $consent->granted) {
            return RealtimeMediaMode::LibraryAssist;
        }

        $ageYears = $selfConsentAgeThreshold === null
            ? null
            : $this->ages->ageYears(userId: $studentId);

        if (! $this->writerIsAuthorized(
            actorId: $consent->actorId,
            studentId: $studentId,
            selfConsentAgeThreshold: $selfConsentAgeThreshold,
            studentAgeYears: $ageYears,
        )) {
            return RealtimeMediaMode::LibraryAssist;
        }

        return RealtimeMediaMode::Hybrid;
    }

    public function voiceGranted(string $studentId): bool
    {
        $consent = $this->platform(studentId: $studentId, type: self::VOICE_TYPE);

        return $consent !== null && $consent->granted;
    }

    public function writerIsAuthorized(
        string $actorId,
        string $studentId,
        ?int $selfConsentAgeThreshold,
        ?int $studentAgeYears,
    ): bool {
        if ($actorId !== $studentId) {
            return true;
        }

        if ($selfConsentAgeThreshold === null || $studentAgeYears === null) {
            return false;
        }

        return $studentAgeYears >= $selfConsentAgeThreshold;
    }

    private function platform(string $studentId, string $type): ?ConsentRecord
    {
        return $this->tenant->runPlatform(
            operation: fn (): ?ConsentRecord => $this->consents->current(
                studentId: $studentId,
                type: $type,
                scope: ConsentScope::Platform,
                schoolId: null,
            ),
        );
    }
}
