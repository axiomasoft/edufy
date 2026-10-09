<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Contracts\InteractiveTransferPort;
use AiCore\Domain\Models\AiPrimaryCollection;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;

/** Сначала запись первичного сбора в базе РФ, затем гейт, и только потом внешний вызов. */
final readonly class DispatchInteractiveTransfer
{
    public function __construct(
        private CrossBorderInteractiveGate|false|null $gate = null,
        private InteractiveTransferPort|false|null $transfer = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(
        string $studentId,
        string $schoolId,
        string $adapterName,
        string $kind,
        string $body,
        DateTimeImmutable $asOf,
    ): CrossBorderDecision {
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);

        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.compliance.dispatchinteractivetransfer.execute');
        AiPrimaryCollection::query()->create([
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'kind' => in_array($kind, ['stt', 'tts', 'voice'], true) ? 'voice' : 'transcript',
            'body' => $body,
            'adapter_name' => $adapterName,
            'stored_at' => now(),
        ]);

        $decision = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->gate, \AiCore\Application\Compliance\CrossBorderInteractiveGate::class)->authorize(
            studentId: $studentId,
            schoolId: $schoolId,
            adapterName: $adapterName,
            kind: $kind,
            asOf: $asOf,
        );

        if ($decision->allowed) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->transfer, \AiCore\Contracts\InteractiveTransferPort::class)->invoke(adapterName: $adapterName, kind: $kind, body: $body);
        }

        return $decision;
    }
}
