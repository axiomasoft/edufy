<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Contracts\InteractiveTransferPort;
use AiCore\Domain\Models\AiPrimaryCollection;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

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
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);

        RuntimeOwnerAdmission::requireFor('ai.application.compliance.dispatchinteractivetransfer.execute', 'ai');
        AiPrimaryCollection::query()->create([
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'kind' => in_array($kind, ['stt', 'tts', 'voice'], true) ? 'voice' : 'transcript',
            'body' => $body,
            'adapter_name' => $adapterName,
            'stored_at' => now(),
        ]);

        $decision = RuntimeOwnerAdmission::resolveCollaborator($this->gate, CrossBorderInteractiveGate::class)->authorize(
            studentId: $studentId,
            schoolId: $schoolId,
            adapterName: $adapterName,
            kind: $kind,
            asOf: $asOf,
        );

        if ($decision->allowed) {
            RuntimeOwnerAdmission::resolveCollaborator($this->transfer, InteractiveTransferPort::class)->invoke(adapterName: $adapterName, kind: $kind, body: $body);
        }

        return $decision;
    }
}
