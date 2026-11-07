<?php

declare(strict_types=1);

namespace SchoolOrg\Application\AssistedProcess;

use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessPort;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessView;
use SchoolOrg\Domain\Enums\EventParticipantStatus;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;

/**
 * P10 (I34, I45): Coordinates package-assisted parent and school internal process views and
 * exact confirmed Action effects over SchoolOrg native tables (org_school_events, org_school_event_participants).
 */
final readonly class SchoolAssistedProcessCoordinator
{
    private const FORBIDDEN_PARENT_KEYS = [
        'individual_student_grades',
        'peer_student_names',
        'internal_staff_comment',
        'disciplinary_rank',
    ];

    public function __construct(
        private SchoolAssistedProcessPort $port,
        private ?TenantContext $tenant = null,
    ) {}

    /**
     * @param  array<string, mixed>  $ownerFacts
     */
    public function composeProcessView(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        array $ownerFacts,
    ): SchoolAssistedProcessView {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        $stripped = [];
        $sanitized = $ownerFacts;
        foreach (self::FORBIDDEN_PARENT_KEYS as $forbiddenKey) {
            if (array_key_exists($forbiddenKey, $sanitized)) {
                $stripped[] = $forbiddenKey;
                unset($sanitized[$forbiddenKey]);
            }
        }

        $view = $this->port->buildAssistedProcessView(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            operationId: $operationId,
            factRevision: $factRevision,
            ownerFacts: $sanitized,
        );

        if ($stripped !== []) {
            return new SchoolAssistedProcessView(
                schoolId: $view->schoolId,
                processId: $view->processId,
                processKind: $view->processKind,
                audience: $view->audience,
                actorId: $view->actorId,
                studentId: $view->studentId,
                operationId: $view->operationId,
                factRevision: $view->factRevision,
                status: $view->status,
                confirmable: $view->confirmable,
                dataMinimized: true,
                minimizedFields: $view->minimizedFields,
                strippedFields: array_values(array_unique([...$view->strippedFields, ...$stripped])),
                ownerFacts: $view->ownerFacts,
                proposalPayload: $view->proposalPayload,
                ownerEffectRef: $view->ownerEffectRef,
                reason: $view->reason,
                replayed: $view->replayed,
                recoveredFromLostCommit: $view->recoveredFromLostCommit,
                metadata: $view->metadata,
            );
        }

        return $view;
    }

    /**
     * @param  array<string, mixed>  $actionPayload
     */
    public function applyConfirmedAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $actionId,
        string $operationId,
        string $factRevision,
        string $proposalDigest,
        array $actionPayload,
        ?string $schoolEventId = null,
    ): SchoolAssistedProcessView {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        if (($actionPayload['infer_official_grade'] ?? false) === true) {
            throw new DomainException('H07_SCHOOL_PROCESS_CANNOT_INFER_OFFICIAL_GRADE');
        }

        $view = $this->port->applyConfirmedProcessAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            audience: $audience,
            actorId: $actorId,
            studentId: $studentId,
            actionId: $actionId,
            operationId: $operationId,
            factRevision: $factRevision,
            proposalDigest: $proposalDigest,
            actionPayload: $actionPayload,
        );

        if ($schoolEventId !== null && $view->status === 'effect_applied' && ! $view->replayed) {
            DB::transaction(function () use ($schoolId, $schoolEventId, $actorId, $actionPayload): void {
                $event = SchoolEvent::query()->whereKey($schoolEventId)->where('school_id', $schoolId)->first();
                if ($event === null) {
                    throw new DomainException('SCHOOL_PROCESS_EVENT_NOT_FOUND');
                }
                if (($actionPayload['participant_rsvp'] ?? null) === 'confirmed') {
                    $participant = SchoolEventParticipant::query()
                        ->where('event_id', $event->id)
                        ->where('user_id', $actorId)
                        ->first();
                    if ($participant !== null) {
                        $participant->update([
                            'status' => EventParticipantStatus::Confirmed,
                            'responded_at' => now(),
                        ]);
                    }
                }
            });
        }

        return $view;
    }

    public function reconcileAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
    ): SchoolAssistedProcessView {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        return $this->port->reconcileConfirmedProcessAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            actionId: $actionId,
            operationId: $operationId,
        );
    }

    public function revokeAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
        string $actorId,
        string $reason,
        ?string $schoolEventId = null,
    ): SchoolAssistedProcessView {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        if (trim($reason) === '') {
            throw new DomainException('SCHOOL_PROCESS_REVOKE_REASON_REQUIRED');
        }

        $view = $this->port->revokeConfirmedProcessAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: $processKind,
            actionId: $actionId,
            operationId: $operationId,
            actorId: $actorId,
            reason: $reason,
        );

        if ($schoolEventId !== null && $view->status === 'effect_revoked') {
            DB::transaction(function () use ($schoolId, $schoolEventId, $actorId): void {
                $event = SchoolEvent::query()->whereKey($schoolEventId)->where('school_id', $schoolId)->first();
                if ($event !== null) {
                    SchoolEventParticipant::query()
                        ->where('event_id', $event->id)
                        ->where('user_id', $actorId)
                        ->update([
                            'status' => EventParticipantStatus::Declined,
                            'responded_at' => now(),
                        ]);
                }
            });
        }

        return $view;
    }

    private function assertNoEnclosingTransaction(): void
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('SCHOOL_ASSISTED_PROCESS_REQUIRES_NO_ENCLOSING_TRANSACTION');
        }
    }

    private function assertSchoolContext(string $schoolId): void
    {
        $stored = $this->tenant?->key()->storedId();
        if ($stored !== null && $stored !== $schoolId) {
            throw new DomainException('SCHOOL_ASSISTED_PROCESS_TENANT_MISMATCH');
        }
    }
}
