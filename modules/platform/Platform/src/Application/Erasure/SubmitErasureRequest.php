<?php

declare(strict_types=1);

namespace Platform\Application\Erasure;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ErasureRequest;

final readonly class SubmitErasureRequest
{
    public function __construct(private AuditPort $audit, private TenantContext $tenant) {}

    // Доверенный административный вход; аутентификация витрины и step-up вне P5.5.
    public function execute(string $subjectUserId, string $requestedBy): ErasureRequest
    {
        return DB::transaction(callback: function () use ($subjectUserId, $requestedBy): ErasureRequest {
            /** @var ErasureRequest $request */
            $request = ErasureRequest::query()->create(['subject_user_id' => $subjectUserId, 'requested_by' => $requestedBy, 'requested_at' => now(), 'sla_due_at' => now()->addDays(30), 'school_id' => $this->tenant->key()->storedId()]);
            $this->audit->write(new AuditRecord(action: 'privacy.erasure.requested', actorId: $requestedBy, schoolId: $request->school_id, objectType: 'erasure_request', objectId: $request->id, payload: ['subject_user_id' => $subjectUserId, 'sla_due_at' => $request->sla_due_at->toIso8601String()]));

            return $request;
        });
    }
}
