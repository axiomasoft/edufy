<?php

declare(strict_types=1);

namespace AiCore\Application\Compliance;

use AiCore\Contracts\InteractiveTransferPort;
use AiCore\Domain\Models\AiPrimaryCollection;
use DateTimeImmutable;
use Platform\Contracts\TenantContext;

/** Сначала запись первичного сбора в базе РФ, затем гейт, и только потом внешний вызов. */
final readonly class DispatchInteractiveTransfer
{
    public function __construct(
        private CrossBorderInteractiveGate $gate,
        private InteractiveTransferPort $transfer,
        private TenantContext $tenant,
    ) {}

    public function execute(
        string $studentId,
        string $schoolId,
        string $adapterName,
        string $kind,
        string $body,
        DateTimeImmutable $asOf,
    ): CrossBorderDecision {
        $this->tenant->assertSchool($schoolId);

        AiPrimaryCollection::query()->create([
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'kind' => in_array($kind, ['stt', 'tts', 'voice'], true) ? 'voice' : 'transcript',
            'body' => $body,
            'adapter_name' => $adapterName,
            'stored_at' => now(),
        ]);

        $decision = $this->gate->authorize(
            studentId: $studentId,
            schoolId: $schoolId,
            adapterName: $adapterName,
            kind: $kind,
            asOf: $asOf,
        );

        if ($decision->allowed) {
            $this->transfer->invoke(adapterName: $adapterName, kind: $kind, body: $body);
        }

        return $decision;
    }
}
