<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Processes;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;
use SchoolOrg\Contracts\SchoolProcessNotificationPort;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;
use SchoolOrg\Domain\Models\ProcessAudit;
use SchoolOrg\Domain\Models\ProcessInstance;
use SchoolOrg\Domain\Models\ProcessReminder;
use SchoolOrg\Domain\Models\ProcessVersion;
use SchoolOrg\Domain\Models\ProcessWorkItem;

final readonly class SchoolReportProcessService
{
    public function __construct(
        private TenantContext $tenant,
        private SchoolProcessAuthorityPort $authority,
        private SchoolProcessPolicyPort $policies,
        private SchoolProcessNotificationPort $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $sourceBindings
     * @param  array<string, mixed>  $contentPayload
     * @param  list<array{task_kind: string, assignee_id: string, due_at: string}>  $initialWorkItems
     */
    public function startReportProcess(
        string $operationId,
        string $actorId,
        string $schoolId,
        string $classId,
        string $academicYearId,
        string $termId,
        string $templateKey,
        int $templateVersion,
        string $reviewerId,
        string $approverId,
        CarbonImmutable $dueAt,
        array $sourceBindings,
        array $contentPayload,
        array $initialWorkItems = [],
    ): ProcessInstance {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'class_term_report', 'start', [
            'class_id' => $classId,
            'academic_year_id' => $academicYearId,
            'term_id' => $termId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'report_process_start_forbidden'));
        }

        $policy = $this->policies->validateProcessPolicy(
            schoolId: $schoolId,
            processKind: 'class_term_report',
            templateKey: $templateKey,
            templateVersion: $templateVersion,
            purpose: 'school.process.class_term_report',
            audienceScope: ['school_id' => $schoolId, 'class_id' => $classId],
        );
        if (! ($policy['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($policy['reason'] ?? 'report_process_policy_rejected'));
        }

        $canonicalActor = (string) ($auth['canonical_actor_id'] ?? $actorId);
        $sourceSha = hash('sha256', json_encode($sourceBindings, JSON_THROW_ON_ERROR));
        $contentSha = hash('sha256', json_encode([$contentPayload, $sourceSha], JSON_THROW_ON_ERROR));

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $operationId,
            $canonicalActor,
            $schoolId,
            $classId,
            $academicYearId,
            $termId,
            $templateKey,
            $templateVersion,
            $policy,
            $reviewerId,
            $approverId,
            $dueAt,
            $sourceBindings,
            $contentPayload,
            $sourceSha,
            $contentSha,
            $initialWorkItems,
        ): ProcessInstance {
            return DB::transaction(function () use (
                $operationId,
                $canonicalActor,
                $schoolId,
                $classId,
                $academicYearId,
                $termId,
                $templateKey,
                $templateVersion,
                $policy,
                $reviewerId,
                $approverId,
                $dueAt,
                $sourceBindings,
                $contentPayload,
                $sourceSha,
                $contentSha,
                $initialWorkItems,
            ): ProcessInstance {
                $process = ProcessInstance::query()->create([
                    'school_id' => $schoolId,
                    'process_kind' => 'class_term_report',
                    'template_key' => $templateKey,
                    'template_version' => $templateVersion,
                    'template_sha256' => $policy['template_sha256'],
                    'status' => 'in_progress',
                    'current_revision' => 1,
                    'class_id' => $classId,
                    'academic_year_id' => $academicYearId,
                    'term_id' => $termId,
                    'purpose' => 'school.process.class_term_report',
                    'audience_scope' => ['school_id' => $schoolId, 'class_id' => $classId],
                    'initiator_id' => $canonicalActor,
                    'author_id' => $canonicalActor,
                    'editor_ids' => [],
                    'responsible_staff_id' => $canonicalActor,
                    'reviewer_id' => $reviewerId,
                    'approver_id' => $approverId,
                    'due_at' => $dueAt,
                    'source_bindings' => $sourceBindings,
                    'content_payload' => $contentPayload,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceSha,
                ]);

                ProcessVersion::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => 1,
                    'status' => 'in_progress',
                    'predecessor_sha256' => null,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceSha,
                    'template_sha256' => $policy['template_sha256'],
                    'content_payload' => $contentPayload,
                    'source_bindings' => $sourceBindings,
                    'author_id' => $canonicalActor,
                    'editor_ids' => [],
                ]);

                foreach ($initialWorkItems as $item) {
                    ProcessWorkItem::query()->create([
                        'school_id' => $schoolId,
                        'process_id' => $process->id,
                        'task_kind' => $item['task_kind'],
                        'assignee_id' => $item['assignee_id'],
                        'status' => 'pending',
                        'due_at' => CarbonImmutable::parse($item['due_at']),
                        'revision' => 1,
                    ]);
                }

                ProcessAudit::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => 1,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActor,
                    'action' => 'start',
                    'before_sha256' => null,
                    'after_sha256' => $contentSha,
                ]);

                return $process;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $resultPayload
     */
    public function completeWorkItem(
        string $actorId,
        string $schoolId,
        string $workItemId,
        array $resultPayload,
        CarbonImmutable $now,
    ): ProcessWorkItem {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'class_term_report', 'complete_work_item', [
            'work_item_id' => $workItemId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'work_item_completion_forbidden'));
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($auth, $actorId, $workItemId, $resultPayload, $now): ProcessWorkItem {
            return DB::transaction(function () use ($auth, $actorId, $workItemId, $resultPayload, $now): ProcessWorkItem {
                /** @var ProcessWorkItem $item */
                $item = ProcessWorkItem::query()->lockForUpdate()->findOrFail($workItemId);
                $canonicalActor = (string) ($auth['canonical_actor_id'] ?? $actorId);
                if ($item->assignee_id !== $canonicalActor) {
                    throw new InvalidAttendanceReport('work_item_must_be_completed_by_assignee');
                }
                $item->status = 'completed';
                $item->completed_at = $now;
                $item->result_payload = $resultPayload;
                $item->save();

                // Completing a work item NEVER auto-approves the owning process or document!
                return $item;
            });
        });
    }

    /**
     * Dispatches overdue or missing-fact reminders outside SQL transactions with idempotency protection.
     *
     * @return list<array{idempotency_key: string, dispatched: bool, duplicate_suppressed: bool}>
     */
    public function dispatchRemindersForOverdueOrMissingFacts(
        string $actorId,
        string $schoolId,
        string $processId,
        string $operationId,
        CarbonImmutable $now,
    ): array {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'class_term_report', 'remind', [
            'process_id' => $processId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'process_reminder_forbidden'));
        }

        /** @var list<array{reminder: ProcessReminder, is_new: bool}> $toDispatch */
        $toDispatch = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $processId, $operationId, $now): array {
            return DB::transaction(function () use ($schoolId, $processId, $operationId, $now): array {
                /** @var ProcessInstance $process */
                $process = ProcessInstance::query()->findOrFail($processId);
                $overdueItems = ProcessWorkItem::query()
                    ->where('process_id', $process->id)
                    ->whereIn('status', ['pending', 'overdue'])
                    ->get();

                $intents = [];
                foreach ($overdueItems as $item) {
                    if ($item->due_at !== null && $now->greaterThan($item->due_at)) {
                        $item->status = 'overdue';
                        $item->save();

                        $idempotencyKey = "overdue:{$process->id}:{$item->id}:r{$item->revision}";
                        $existing = ProcessReminder::query()
                            ->where('idempotency_key', $idempotencyKey)
                            ->lockForUpdate()
                            ->first();
                        if ($existing !== null) {
                            $intents[] = ['reminder' => $existing, 'is_new' => false];

                            continue;
                        }
                        $created = ProcessReminder::query()->create([
                            'school_id' => $schoolId,
                            'process_id' => $process->id,
                            'work_item_id' => $item->id,
                            'recipient_id' => $item->assignee_id,
                            'reminder_kind' => 'overdue_task',
                            'idempotency_key' => $idempotencyKey,
                            'operation_id' => $operationId,
                            'status' => 'pending',
                        ]);
                        $intents[] = ['reminder' => $created, 'is_new' => true];
                    }
                }

                return $intents;
            });
        });

        $results = [];
        foreach ($toDispatch as $entry) {
            /** @var ProcessReminder $reminder */
            $reminder = $entry['reminder'];
            if (! $entry['is_new'] && $reminder->status === 'sent') {
                $results[] = [
                    'idempotency_key' => $reminder->idempotency_key,
                    'dispatched' => false,
                    'duplicate_suppressed' => true,
                ];

                continue;
            }

            // Strictly outside SQL transaction!
            $this->notifications->dispatchProcessNotification(
                schoolId: $schoolId,
                processId: $processId,
                recipientId: $reminder->recipient_id,
                kind: $reminder->reminder_kind,
                idempotencyKey: $reminder->idempotency_key,
                operationId: $operationId,
                payload: ['work_item_id' => $reminder->work_item_id, 'kind' => $reminder->reminder_kind],
            );

            $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($reminder, $now): void {
                $reminder->status = 'sent';
                $reminder->dispatched_at = $now;
                $reminder->save();
            });

            $results[] = [
                'idempotency_key' => $reminder->idempotency_key,
                'dispatched' => true,
                'duplicate_suppressed' => false,
            ];
        }

        return $results;
    }

    public function reassignWorkItem(
        string $actorId,
        string $schoolId,
        string $workItemId,
        string $newAssigneeId,
        CarbonImmutable $newDueAt,
    ): ProcessWorkItem {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'class_term_report', 'reassign', [
            'work_item_id' => $workItemId,
            'new_assignee_id' => $newAssigneeId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'work_item_reassign_forbidden'));
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($workItemId, $newAssigneeId, $newDueAt): ProcessWorkItem {
            return DB::transaction(function () use ($workItemId, $newAssigneeId, $newDueAt): ProcessWorkItem {
                /** @var ProcessWorkItem $item */
                $item = ProcessWorkItem::query()->lockForUpdate()->findOrFail($workItemId);
                $item->assignee_id = $newAssigneeId;
                $item->status = 'pending';
                $item->due_at = $newDueAt;
                $item->revision = $item->revision + 1;
                $item->save();

                /** @var ProcessInstance $process */
                $process = ProcessInstance::query()->lockForUpdate()->findOrFail($item->process_id);
                $process->assignment_revision = $process->assignment_revision + 1;
                $process->preview_binding = null;
                $process->save();

                return $item;
            });
        });
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('process_external_io_inside_transaction_forbidden');
        }
    }
}
