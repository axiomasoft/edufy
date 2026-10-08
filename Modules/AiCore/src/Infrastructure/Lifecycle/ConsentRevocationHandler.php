<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\ErasureReviewSource;
use Platform\Contracts\TenantContext;

final readonly class ConsentRevocationHandler
{
    public const string CONSENT_TYPE = 'ai_behavior_analysis';

    public function __construct(private ConsentService $consents, private TenantContext $tenant, private ErasureReviewSource $erasure) {}

    public function assertProfileUpdatesAllowed(string $studentId, ?string $schoolId = null): void
    {
        if ($schoolId !== null) {
            $this->tenant->assertSchool($schoolId);
            if ($this->erasure->requests(studentId: $studentId) !== []) {
                throw ValidationException::withMessages(['consent' => 'AI artifact writes are blocked by erasure.']);
            }
            $schoolConsent = $this->consents->current(studentId: $studentId, type: self::CONSENT_TYPE,
                scope: ConsentScope::School, schoolId: $schoolId);
            if ($schoolConsent !== null && ! $schoolConsent->granted) {
                throw ValidationException::withMessages(['consent' => 'School AI behavior consent revoked.']);
            }
        }
        $this->tenant->runPlatform(operation: function () use ($studentId): void {
            if ($this->erasure->requests(studentId: $studentId) !== []) {
                throw ValidationException::withMessages(['consent' => 'AI artifact writes are blocked by erasure.']);
            }
            $current = $this->consents->current(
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
