<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Processes;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\DeferredIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;
use SchoolOrg\Domain\Models\ProcessInstance;
use SchoolOrg\Domain\Models\ProcessVersion;
use Throwable;

final readonly class CrmDocumentBridge
{
    public const string EVENT = 'showcase.enrollment.activated';

    public const string CONSUMER_KEY = 'school.crm_document_bridge';

    private const string KIND = 'school.crm_enrollment_folder';

    private const array FORBIDDEN_PAYLOAD_FIELDS = [
        'phone', 'email', 'parent_name', 'comment', 'consent_text', 'student_name', 'actor_credential',
    ];

    public function __construct(private SchoolCrmWorkspaceCoordinator $workspace, private TenantContext $tenant) {}

    public function handle(EventEnvelopeData $event): ?DeferredIntent
    {
        if ($event->name !== self::EVENT || $event->schemaVersion !== 1) {
            return null;
        }

        $payload = $event->payload;
        $ids = ['enrollment_request_id', 'enrollment_id', 'school_id', 'student_id', 'vault_folder_node_id', 'order_operation_id', 'invoice_operation_id'];
        if ($event->schoolId !== ($payload['school_id'] ?? null)
            || array_intersect(array_keys($payload), self::FORBIDDEN_PAYLOAD_FIELDS) !== []
            || array_diff(array_keys($payload), [...$ids, 'paid_service_ref']) !== []
            || ! array_key_exists('paid_service_ref', $payload)
            || $event->actor['type'] !== 'user') {
            throw new LogicException('Invalid CRM activation payload or school scope.');
        }
        foreach ([$event->actor['id'], ...array_map(static fn (string $field) => $payload[$field] ?? null, $ids)] as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('CRM activation identifiers must be UUIDs.');
            }
        }

        $schoolId = $payload['school_id'];
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        $processId = Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:school-crm:'.$schoolId.':'.$payload['enrollment_request_id'])->toString();
        $bindings = ['enrollment_request_id' => $payload['enrollment_request_id'], 'enrollment_id' => $payload['enrollment_id'],
            'lead_folder_node_id' => $payload['vault_folder_node_id']];
        $process = ProcessInstance::query()->createOrFirst(['id' => $processId, 'school_id' => $schoolId], [
            'process_kind' => self::KIND,
            'template_key' => 'crm.enrollment',
            'template_version' => 1,
            'template_sha256' => hash('sha256', 'crm.enrollment:v1'),
            'status' => 'workspace_pending',
            'student_id' => $payload['student_id'],
            'purpose' => 'school.process.crm_enrollment',
            'audience_scope' => ['school_id' => $schoolId],
            'initiator_id' => $event->actor['id'],
            'author_id' => $event->actor['id'],
            'editor_ids' => [],
            'source_bindings' => $bindings,
            'content_payload' => [],
            'content_sha256' => hash('sha256', '[]'),
            'source_binding_sha256' => hash('sha256', json_encode($bindings, JSON_THROW_ON_ERROR)),
        ]);

        if ($process->process_kind !== self::KIND || $process->student_id !== $payload['student_id']
            || $process->initiator_id !== $event->actor['id']
            || array_intersect_key($process->source_bindings, $bindings) != $bindings) {
            throw new LogicException('Enrollment event conflicts with retained CRM process custody.');
        }

        if (DB::transactionLevel() === 0) {
            $this->synchronize($schoolId, $processId);

            return null;
        }

        return new DeferredIntent(self::KIND, $schoolId.':'.$processId);
    }

    public function resumePending(): void
    {
        $pending = DB::table('carrier_intents')->where([
            'consumer_key' => self::CONSUMER_KEY, 'kind' => self::KIND, 'state' => 'pending',
        ]);
        foreach ($pending->lazyById() as $row) {
            [$schoolId, $processId] = explode(':', $row->idempotency_key, 2);
            try {
                $this->tenant->runFor(new TenantKey('school', $schoolId), fn () => $this->synchronize($schoolId, $processId));
                $pending->clone()->where('id', $row->id)->update(['state' => 'confirmed', 'updated_at' => now()]);
            } catch (Throwable $failure) {
                report($failure);
            }
        }
    }

    private function synchronize(string $schoolId, string $processId): void
    {
        $process = ProcessInstance::query()->whereKey($processId)->where('process_kind', self::KIND)->sole();
        if ($process->status !== 'workspace_pending') {
            return;
        }

        $folder = $this->workspace->provision($schoolId, $processId,
            Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy:school-crm:process-folder:'.$processId)->toString(),
            $process->initiator_id);

        DB::transaction(function () use ($processId, $folder): void {
            $process = ProcessInstance::query()->whereKey($processId)->lockForUpdate()->sole();
            if ($process->status === 'workspace_pending') {
                $bindings = $process->source_bindings + ['process_folder_node_id' => $folder];
                $digest = hash('sha256', json_encode($bindings, JSON_THROW_ON_ERROR));
                ProcessVersion::query()->create([
                    'school_id' => $process->school_id,
                    'process_id' => $process->id,
                    'revision' => 1,
                    'status' => 'draft',
                    'content_sha256' => $process->content_sha256,
                    'source_binding_sha256' => $digest,
                    'template_sha256' => $process->template_sha256,
                    'content_payload' => $process->content_payload,
                    'source_bindings' => $bindings,
                    'author_id' => $process->author_id,
                    'editor_ids' => $process->editor_ids,
                ]);
                $process->update(['status' => 'draft', 'source_bindings' => $bindings, 'source_binding_sha256' => $digest]);
            } elseif (($process->source_bindings['process_folder_node_id'] ?? null) !== $folder) {
                throw new LogicException('Files returned conflicting folder IDs for the same process operation.');
            }
        });
    }
}
