<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\ErasureReviewSource;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ConsentRevocationHandler
{
    public const string CONSENT_TYPE = 'ai_behavior_analysis';

    public function __construct(private ConsentService|false|null $consents = null, private TenantContext|false|null $tenant = null, private ErasureReviewSource|false|null $erasure = null) {}

    public function assertProfileUpdatesAllowed(string $studentId, ?string $schoolId = null): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.lifecycle.consentrevocationhandler.assertProfileUpdatesAllowed');
        if ($schoolId !== null) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);
            if (\AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->erasure, \Platform\Contracts\ErasureReviewSource::class)->requests(studentId: $studentId) !== []) {
                throw ValidationException::withMessages(['consent' => 'AI artifact writes are blocked by erasure.']);
            }
            $schoolConsent = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->consents, \Identity\Contracts\ConsentService::class)->current(studentId: $studentId, type: self::CONSENT_TYPE,
                scope: ConsentScope::School, schoolId: $schoolId);
            if ($schoolConsent !== null && ! $schoolConsent->granted) {
                throw ValidationException::withMessages(['consent' => 'School AI behavior consent revoked.']);
            }
        }
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(operation: function () use ($studentId): void {
            if (\AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->erasure, \Platform\Contracts\ErasureReviewSource::class)->requests(studentId: $studentId) !== []) {
                throw ValidationException::withMessages(['consent' => 'AI artifact writes are blocked by erasure.']);
            }
            $current = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->consents, \Identity\Contracts\ConsentService::class)->current(
                studentId: $studentId,
                type: self::CONSENT_TYPE,
                scope: ConsentScope::Platform,
                schoolId: null,
            );

            if ($current !== null && ! $current->granted) {
                throw ValidationException::withMessages(messages: [
                    'consent' => ['ai_behavior_analysis consent revoked; profile updates are blocked.'],
                ]);
            }
        });
    }

    public function profileUpdatesAllowed(string $studentId): bool
    {
        try {
            $this->assertProfileUpdatesAllowed(studentId: $studentId);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }
}
