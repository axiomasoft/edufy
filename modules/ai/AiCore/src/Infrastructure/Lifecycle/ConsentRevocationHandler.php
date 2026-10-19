<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Contracts\ProfileWriteAdmission;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Validation\ValidationException;

final readonly class ConsentRevocationHandler implements ProfileWriteAdmission
{
    public const string CONSENT_TYPE = 'ai_behavior_analysis';

    public function __construct(private ConsentService|false|null $consents = null, private TenantContext|false|null $tenant = null, private ErasureReviewSource|false|null $erasure = null) {}

    public function assertProfileUpdatesAllowed(string $studentId, ?string $schoolId = null): void
    {
        OwnerAdmission::require('ai.infrastructure.lifecycle.consentrevocationhandler.assertProfileUpdatesAllowed');
        if ($schoolId !== null) {
            TenantKey::assertColumn(OwnerAdmission::resolve($this->tenant, TenantContext::class), $schoolId);
            if (OwnerAdmission::resolve($this->erasure, ErasureReviewSource::class)->requests(studentId: $studentId) !== []) {
                throw ValidationException::withMessages(['consent' => 'AI artifact writes are blocked by erasure.']);
            }
            $schoolConsent = OwnerAdmission::resolve($this->consents, ConsentService::class)->current(studentId: $studentId, type: self::CONSENT_TYPE,
                scope: ConsentScope::School, schoolId: $schoolId);
            if ($schoolConsent !== null && ! $schoolConsent->granted) {
                throw ValidationException::withMessages(['consent' => 'School AI behavior consent revoked.']);
            }
        }
        OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), operation: function () use ($studentId): void {
            if (OwnerAdmission::resolve($this->erasure, ErasureReviewSource::class)->requests(studentId: $studentId) !== []) {
                throw ValidationException::withMessages(['consent' => 'AI artifact writes are blocked by erasure.']);
            }
            $current = OwnerAdmission::resolve($this->consents, ConsentService::class)->current(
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
