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
use SchoolOrg\Domain\Enums\EventParticipantRole;
use SchoolOrg\Domain\Enums\EventParticipantStatus;
use SchoolOrg\Domain\Enums\SchoolEventKind;
use SchoolOrg\Domain\Models\ProcessAudit;
use SchoolOrg\Domain\Models\ProcessInstance;
use SchoolOrg\Domain\Models\ProcessReminder;
use SchoolOrg\Domain\Models\ProcessVersion;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;

final readonly class ParentMeetingProcessService
{
    public function __construct(
        private TenantContext $tenant,
        private SchoolProcessAuthorityPort $authority,
        private SchoolProcessPolicyPort $policies,
        private SchoolProcessNotificationPort $notifications,
    ) {}

    /**
     * Binds to an existing SchoolEvent (event_kind = parent_meeting) without duplicating SchoolEvent.
     *
     * @param  array<string, mixed>  $agendaPayload
     * @param  array<string, mixed>  $sourceBindings
     */
    public function bindMeetingProcessToEvent(
        string $operationId,
        string $actorId,
        string $schoolId,
        string $classId,
        string $schoolEventId,
        string $templateKey,
        int $templateVersion,
        string $reviewerId,
        string $approverId,
        array $agendaPayload,
        array $sourceBindings,
    ): ProcessInstance {
        $this->assertOutsideTransaction();

        // SchoolEvent.organizer_id is a stored fact, never trusted as self-sufficient authorization!
        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'parent_meeting', 'bind_event', [
            'class_id' => $classId,
            'school_event_id' => $schoolEventId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'parent_meeting_bind_forbidden'));
        }

        $policy = $this->policies->validateProcessPolicy(
            schoolId: $schoolId,
            processKind: 'parent_meeting',
            templateKey: $templateKey,
            templateVersion: $templateVersion,
            purpose: 'school.process.parent_meeting',
            audienceScope: ['school_id' => $schoolId, 'class_id' => $classId],
        );
        if (! ($policy['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($policy['reason'] ?? 'parent_meeting_policy_rejected'));
        }

        $this->assertSanitizedClassAgenda($agendaPayload);
        $canonicalActor = (string) ($auth['canonical_actor_id'] ?? $actorId);
        $sourceSha = hash('sha256', json_encode($sourceBindings, JSON_THROW_ON_ERROR));
        $contentSha = hash('sha256', json_encode([$schoolEventId, $agendaPayload, $sourceSha], JSON_THROW_ON_ERROR));

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $operationId,
            $canonicalActor,
            $schoolId,
            $classId,
            $schoolEventId,
            $templateKey,
            $templateVersion,
            $policy,
            $reviewerId,
            $approverId,
            $agendaPayload,
            $sourceBindings,
            $sourceSha,
            $contentSha,
        ): ProcessInstance {
            return DB::transaction(function () use (
                $operationId,
                $canonicalActor,
                $schoolId,
                $classId,
                $schoolEventId,
                $templateKey,
                $templateVersion,
                $policy,
                $reviewerId,
                $approverId,
                $agendaPayload,
                $sourceBindings,
                $sourceSha,
                $contentSha,
            ): ProcessInstance {
                /** @var SchoolEvent|null $event */
                $event = SchoolEvent::query()->find($schoolEventId);
                if ($event === null || $event->event_kind !== SchoolEventKind::ParentMeeting) {
                    throw new InvalidAttendanceReport('parent_meeting_requires_existing_parent_meeting_school_event');
                }

                $existing = ProcessInstance::query()
                    ->where('process_kind', 'parent_meeting')
                    ->where('school_event_id', $schoolEventId)
                    ->first();
                if ($existing !== null) {
                    throw new InvalidAttendanceReport('parent_meeting_process_already_bound_to_event');
                }

                $process = ProcessInstance::query()->create([
                    'school_id' => $schoolId,
                    'process_kind' => 'parent_meeting',
                    'template_key' => $templateKey,
                    'template_version' => $templateVersion,
                    'template_sha256' => $policy['template_sha256'],
                    'status' => 'draft',
                    'current_revision' => 1,
                    'class_id' => $classId,
                    'school_event_id' => $schoolEventId,
                    'purpose' => 'school.process.parent_meeting',
                    'audience_scope' => ['school_id' => $schoolId, 'class_id' => $classId],
                    'initiator_id' => $canonicalActor,
                    'author_id' => $canonicalActor,
                    'editor_ids' => [],
                    'responsible_staff_id' => $canonicalActor,
                    'reviewer_id' => $reviewerId,
                    'approver_id' => $approverId,
                    'source_bindings' => $sourceBindings,
                    'content_payload' => $agendaPayload,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceSha,
                ]);

                ProcessVersion::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => 1,
                    'status' => 'draft',
                    'predecessor_sha256' => null,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceSha,
                    'template_sha256' => $policy['template_sha256'],
                    'content_payload' => $agendaPayload,
                    'source_bindings' => $sourceBindings,
                    'author_id' => $canonicalActor,
                    'editor_ids' => [],
                ]);

                ProcessAudit::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => 1,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActor,
                    'action' => 'bind_parent_meeting',
                    'before_sha256' => null,
                    'after_sha256' => $contentSha,
                ]);

                return $process;
            });
        });
    }

    /**
     * Re-verifies current active student roster and guardian visibility right before dispatch outside SQL locks.
     *
     * @param  list<array{guardian_id: string, student_id: string}>  $candidateGuardians
     * @param  list<string>  $currentActiveClassStudentIds
     * @return array{invited_guardians: list<string>, excluded_guardians: list<string>}
     */
    public function dispatchMeetingInvitations(
        string $actorId,
        string $schoolId,
        string $processId,
        string $operationId,
        array $candidateGuardians,
        array $currentActiveClassStudentIds,
        CarbonImmutable $now,
    ): array {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'parent_meeting', 'invite', [
            'process_id' => $processId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'parent_meeting_invite_forbidden'));
        }

        /** @var ProcessInstance $process */
        $process = $this->tenant->runFor(new TenantKey('school', $schoolId), fn () => ProcessInstance::query()->findOrFail($processId));
        $this->assertSanitizedClassAgenda($process->content_payload);

        $invited = [];
        $excluded = [];

        foreach ($candidateGuardians as $pair) {
            $guardianId = $pair['guardian_id'];
            $studentId = $pair['student_id'];

            if (! in_array($studentId, $currentActiveClassStudentIds, true)) {
                $excluded[] = $guardianId;

                continue;
            }

            $visibility = $this->authority->authorizeRecipientVisibility(
                recipientId: $guardianId,
                studentId: $studentId,
                schoolId: $schoolId,
                purpose: 'school.process.parent_meeting.invite',
            );
            if (! ($visibility['allowed'] ?? false)) {
                $excluded[] = $guardianId;

                continue;
            }

            $idempotencyKey = "meeting_invite:{$process->id}:{$guardianId}";

            $alreadySent = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $process, $guardianId, $idempotencyKey, $operationId, $now): bool {
                return DB::transaction(function () use ($schoolId, $process, $guardianId, $idempotencyKey, $operationId, $now): bool {
                    $existing = ProcessReminder::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();
                    if ($existing !== null && $existing->status === 'sent') {
                        return true;
                    }
                    if ($existing === null) {
                        ProcessReminder::query()->create([
                            'school_id' => $schoolId,
                            'process_id' => $process->id,
                            'recipient_id' => $guardianId,
                            'reminder_kind' => 'meeting_invitation',
                            'idempotency_key' => $idempotencyKey,
                            'operation_id' => $operationId,
                            'status' => 'pending',
                        ]);
                    }

                    // Record participant as Invited (NEVER auto-confirmed or auto-present!)
                    $participant = SchoolEventParticipant::query()
                        ->where('event_id', (string) $process->school_event_id)
                        ->where('user_id', $guardianId)
                        ->first();
                    if ($participant === null) {
                        SchoolEventParticipant::query()->create([
                            'event_id' => (string) $process->school_event_id,
                            'user_id' => $guardianId,
                            'participant_role' => EventParticipantRole::Parent,
                            'status' => EventParticipantStatus::Invited,
                            'invited_at' => $now,
                        ]);
                    }

                    return false;
                });
            });

            if (! $alreadySent) {
                $this->notifications->dispatchProcessNotification(
                    schoolId: $schoolId,
                    processId: $process->id,
                    recipientId: $guardianId,
                    kind: 'meeting_invitation',
                    idempotencyKey: $idempotencyKey,
                    operationId: $operationId,
                    payload: ['school_event_id' => $process->school_event_id],
                );

                $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($idempotencyKey, $now): void {
                    ProcessReminder::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->update(['status' => 'sent', 'dispatched_at' => $now]);
                });
            }

            $invited[] = $guardianId;
        }

        return [
            'invited_guardians' => array_values(array_unique($invited)),
            'excluded_guardians' => array_values(array_unique($excluded)),
        ];
    }

    public function approveMeetingProtocol(
        string $approverActorId,
        string $schoolId,
        string $processId,
        int $expectedRevision,
        string $expectedContentSha256,
        string $operationId,
    ): ProcessInstance {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($approverActorId, $schoolId, 'parent_meeting', 'approve_protocol', [
            'process_id' => $processId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'parent_meeting_protocol_approve_forbidden'));
        }
        $canonicalApprover = (string) ($auth['canonical_actor_id'] ?? $approverActorId);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $canonicalApprover,
            $schoolId,
            $processId,
            $expectedRevision,
            $expectedContentSha256,
            $operationId,
        ): ProcessInstance {
            return DB::transaction(function () use (
                $canonicalApprover,
                $schoolId,
                $processId,
                $expectedRevision,
                $expectedContentSha256,
                $operationId,
            ): ProcessInstance {
                /** @var ProcessInstance $process */
                $process = ProcessInstance::query()->lockForUpdate()->findOrFail($processId);
                if ($process->current_revision !== $expectedRevision) {
                    throw new InvalidAttendanceReport('parent_meeting_revision_conflict');
                }
                if ($process->author_id === $canonicalApprover) {
                    throw new InvalidAttendanceReport('protocol_approver_must_differ_from_author');
                }
                if ($process->content_sha256 !== $expectedContentSha256) {
                    throw new InvalidAttendanceReport('protocol_content_sha256_mismatch');
                }

                $process->status = 'approved';
                $process->approved_revision = $process->current_revision;
                $process->approval_receipt = [
                    'actor_id' => $canonicalApprover,
                    'operation_id' => $operationId,
                    'content_sha256' => $process->content_sha256,
                ];
                $process->save();

                ProcessAudit::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => $process->current_revision,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalApprover,
                    'action' => 'approve_meeting_protocol',
                    'before_sha256' => $process->content_sha256,
                    'after_sha256' => $process->content_sha256,
                ]);

                return $process;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $agendaPayload
     */
    private function assertSanitizedClassAgenda(array $agendaPayload): void
    {
        $forbidden = ['individual_student_grades', 'student_characteristic_excerpt', 'raw_ai_transcript', 'discipline_case_student_id'];
        $encoded = json_encode($agendaPayload, JSON_THROW_ON_ERROR);
        foreach ($forbidden as $field) {
            if (str_contains($encoded, '"'.$field.'"')) {
                throw new InvalidAttendanceReport("forbidden_individual_student_data_in_class_meeting:{$field}");
            }
        }
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('parent_meeting_external_io_inside_transaction_forbidden');
        }
    }
}
