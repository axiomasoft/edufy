<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Identity\StudentAgeReader;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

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
        private ConsentService|false|null $consents = null,
        private TenantContext|false|null $tenant = null,
        private StudentAgeReader|false|null $ages = null,
    ) {}

    public function maximum(string $studentId, ?int $selfConsentAgeThreshold = null): RealtimeMediaMode
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.consent.resolveconsentceiling.maximum', 'ai');
        $consent = $this->platform(studentId: $studentId, type: self::BIOMETRIC_TYPE);
        if ($consent === null || ! $consent->granted) {
            return RealtimeMediaMode::LibraryAssist;
        }

        $ageYears = $selfConsentAgeThreshold === null
            ? null
            : RuntimeOwnerAdmission::resolveCollaborator($this->ages, StudentAgeReader::class)->ageYears(userId: $studentId);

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
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.consent.resolveconsentceiling.platform', 'ai');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(),
            operation: fn (): ?ConsentRecord => RuntimeOwnerAdmission::resolveCollaborator($this->consents, ConsentService::class)->current(
                studentId: $studentId,
                type: $type,
                scope: ConsentScope::Platform,
                schoolId: null,
            ),
        );
    }
}
