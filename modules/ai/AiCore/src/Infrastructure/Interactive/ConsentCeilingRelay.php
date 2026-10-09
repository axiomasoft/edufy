<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Interactive;

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\Consent\ResolveConsentCeiling;
use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use Illuminate\Contracts\Foundation\Application;

final readonly class ConsentCeilingRelay implements ConsentService
{
    public function __construct(private ConsentService|false|null $inner = null, private Application|false|null $app = null) {}

    public function grant(ConsentRequest $request): ConsentRecord
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.interactive.consentceilingrelay.grant');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->inner, \AiCore\Application\Ports\Identity\ConsentService::class)->grant($request);
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.interactive.consentceilingrelay.revoke');
        $record = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->inner, \AiCore\Application\Ports\Identity\ConsentService::class)->revoke($request);

        if ($request->type === ResolveConsentCeiling::BIOMETRIC_TYPE && ! $record->granted) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->app, Application::class)->make(InteractiveConsentGate::class)->enforceActive(studentId: $record->studentId);
        }

        return $record;
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.interactive.consentceilingrelay.current');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->inner, \AiCore\Application\Ports\Identity\ConsentService::class)->current(
            studentId: $studentId,
            type: $type,
            scope: $scope,
            schoolId: $schoolId,
        );
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.interactive.consentceilingrelay.currentScoped');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->inner, \AiCore\Application\Ports\Identity\ConsentService::class)->currentScoped(
            studentId: $studentId,
            type: $type,
            scopeType: $scopeType,
            scopeId: $scopeId,
        );
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.interactive.consentceilingrelay.isGranted');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->inner, \AiCore\Application\Ports\Identity\ConsentService::class)->isGranted(studentId: $studentId, type: $type, schoolId: $schoolId);
    }
}
