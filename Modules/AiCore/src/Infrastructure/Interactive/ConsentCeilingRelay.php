<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Interactive;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\Consent\ResolveConsentCeiling;
use Identity\Contracts\ConsentRecord;
use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Illuminate\Contracts\Foundation\Application;

final readonly class ConsentCeilingRelay implements ConsentService
{
    public function __construct(private ConsentService $inner, private Application $app) {}

    public function grant(ConsentRequest $request): ConsentRecord
    {
        return $this->inner->grant($request);
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        $record = $this->inner->revoke($request);

        if ($request->type === ResolveConsentCeiling::BIOMETRIC_TYPE && ! $record->granted) {
            $this->app->make(InteractiveConsentGate::class)->enforceActive(studentId: $record->studentId);
        }

        return $record;
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        return $this->inner->current(
            studentId: $studentId,
            type: $type,
            scope: $scope,
            schoolId: $schoolId,
        );
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        return $this->inner->currentScoped(
            studentId: $studentId,
            type: $type,
            scopeType: $scopeType,
            scopeId: $scopeId,
        );
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        return $this->inner->isGranted(studentId: $studentId, type: $type, schoolId: $schoolId);
    }
}
