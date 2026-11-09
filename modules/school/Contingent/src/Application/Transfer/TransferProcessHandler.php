<?php

declare(strict_types=1);

namespace Contingent\Application\Transfer;

use Contingent\Application\Ports\Identity\AccountReader;
use Contingent\Application\Ports\School\SchoolPermissionReader;
use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\TransferNotifier;
use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Enums\EducationForm;
use Contingent\Domain\Events\SchoolEnrollmentClosed;
use Contingent\Domain\Events\SchoolEnrollmentOpened;
use Contingent\Domain\Events\TransferCompleted;
use Contingent\Domain\Fsm\Guards\TransferGuard;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use DateTimeImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePolicyDenied;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * @phpstan-type TransferSubject array{id: string, student_id: string, from_school_id: string|null, to_school_id: string|null, from_enrollment_id: string|null, to_enrollment_id: string|null, initiated_by: string, agreed_exit_date: string|null, exit_order_id: string|null}
 */
final readonly class TransferProcessHandler implements TransferProcess
{
    public function __construct(
        private StateMachinePort $machines,
        private EnrollmentService $enrollments,
        private TransferGuard $guard,
        private TenantContext $tenant,
        private EventBus $events,
        private EventRegistry $registry,
        private TransferNotifier $notifications,
        private AuditPort $audit,
        private Container $container,
    ) {}

    public function initiate(array $payload, string $actorId): string
    {
        return $this->attempt(edge: 'transfer.initiate', transferId: null, actorId: $actorId, operation: fn (): string => DB::transaction(function () use ($payload, $actorId): string {
            DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['transfer:'.$this->requiredId($payload['student_id'] ?? null)]);

            return $this->machines->create(edge: 'transfer.initiate', subjectType: 'transfer', payload: $payload, actorId: $actorId);
        }));
    }

    public function fire(string $edge, string $transferId, array $payload, string $actorId): string
    {
        return $this->attempt(edge: $edge, transferId: $transferId, actorId: $actorId, operation: fn (): string => $this->machines->fire(edge: $edge, subjectType: 'transfer', subjectId: $transferId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]));
    }

    /** @param array<string, mixed> $payload */
    public function create(array $payload, ?string $actorId): string
    {
        return StudentTransfer::query()->create([
            'student_id' => $payload['student_id'], 'from_school_id' => $payload['from_school_id'] ?? null,
            'to_school_id' => $payload['to_school_id'] ?? null,
            'from_enrollment_id' => isset($payload['from_school_id']) ? $this->guard->activeId(studentId: $this->requiredId($payload['student_id']), schoolId: $this->requiredId($payload['from_school_id'])) : null,
            'status' => 'draft', 'initiated_by' => $actorId, 'reason' => $payload['reason'] ?? null, 'requested_at' => now(),
        ])->id;
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    public function submit(array $subject, array $payload): void
    {
        $this->notify(subject: $subject, edge: 'transfer.submit', schools: [$subject['from_school_id']], includeInitiator: false);
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    public function submitExternal(array $subject, array $payload): void
    {
        $this->notify(subject: $subject, edge: 'transfer.submit_external_donor', schools: [$subject['to_school_id']], includeInitiator: false);
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    public function release(array $subject, array $payload): void
    {
        $date = $this->date($payload['agreed_exit_date'] ?? null);
        $orderId = $payload['exit_order_id'] ?? $payload['order_id'] ?? null;
        if ($orderId === null || ! $this->tenant->runFor(new TenantKey('school', $this->requiredId($subject['from_school_id'])), fn (): bool => EnrollmentOrder::query()->whereKey($orderId)->where(column: 'school_id', operator: '=', value: $subject['from_school_id'])->exists())) {
            throw new LogicException('Приказ должен принадлежать школе-донору.');
        }
        StudentTransfer::query()->whereKey($subject['id'])->update(['agreed_exit_date' => $date, 'exit_order_id' => $orderId]);
        $this->notify(subject: $subject, edge: ($subject['to_school_id'] === null ? 'transfer.donor_release_outbound' : 'transfer.donor_release'), schools: array_filter([$subject['to_school_id']]));
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    public function accept(array $subject, array $payload): void
    {
        $date = $this->date($subject['agreed_exit_date'] ?? ($payload['enrolled_at'] ?? null));
        if (isset($payload['education_form']) && ! is_string($payload['education_form'])) {
            throw new LogicException('Форма обучения должна быть enum-строкой.');
        }
        $form = EducationForm::from(is_string($payload['education_form'] ?? null) ? $payload['education_form'] : 'full_time')->value;
        $this->tenant->runFor(new TenantKey('school', $this->requiredId($subject['to_school_id'])), function () use ($subject, $payload, $date, $form): void {
            $id = $this->enrollments->openSchoolEpisode(studentId: $subject['student_id'], schoolId: $this->requiredId($subject['to_school_id']), educationForm: $form, enrolledAt: $date, entryBasis: 'transfer_in', entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
            StudentTransfer::query()->whereKey($subject['id'])->update(['to_enrollment_id' => $id, 'agreed_exit_date' => $date]);
            $this->events->publish(new SchoolEnrollmentOpened(tenant: $this->tenant, registry: $this->registry, payload: ['student_id' => $subject['student_id'], 'enrollment_id' => $id, 'enrolled_at' => $date, 'education_form' => $form, 'entry_basis' => 'transfer_in'], actor: ['type' => 'user', 'id' => $this->requiredId($payload['_actor_id'])]));
        });
        $this->notify(subject: $subject, edge: 'transfer.accept', schools: array_filter([$subject['from_school_id'], $subject['to_school_id']]));
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    public function reject(array $subject, array $payload): void
    {
        $this->resolution(subject: $subject, payload: $payload);
        $this->notify(subject: $subject, edge: 'transfer.reject', schools: []);
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    public function complete(array $subject, array $payload): void
    {
        $date = $this->date($subject['agreed_exit_date'] ?? null);
        if ($subject['from_school_id'] !== null) {
            $this->tenant->runFor(new TenantKey('school', $this->requiredId($subject['from_school_id'])), function () use ($subject, $payload, $date): void {
                $this->enrollments->closeSchoolEpisode(enrollmentId: $this->requiredId($subject['from_enrollment_id']), leftAt: $date, exitBasis: 'transfer', exitOrderId: $subject['exit_order_id']);
                StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $subject['student_id'])->where(column: 'school_id', operator: '=', value: $subject['from_school_id'])->where(column: 'is_active', operator: '=', value: true)->chunkById(count: 100, callback: function ($rows) use ($date, $subject): void {
                    foreach ($rows as $row) {
                        $this->enrollments->closeClassEnrollment(classEnrollmentId: $row->id, leftAt: $date, leftReason: 'school_transfer', exitOrderId: $subject['exit_order_id']);
                    }
                });
                EnrollmentLeave::query()->where(column: 'enrollment_id', operator: '=', value: $subject['from_enrollment_id'])->whereNull('ended_at')->chunkById(count: 100, callback: function ($rows) use ($date): void {
                    foreach ($rows as $leave) {
                        $this->enrollments->closeLeaveEpisode(leaveId: $leave->id, endedAt: $date);
                    }
                });
                $this->events->publish(new SchoolEnrollmentClosed(
                    tenant: $this->tenant,
                    registry: $this->registry,
                    payload: [
                        'student_id' => $subject['student_id'],
                        'enrollment_id' => $this->requiredId($subject['from_enrollment_id']),
                        'left_at' => $date,
                        'exit_basis' => 'transfer',
                    ],
                    actor: ['type' => 'user', 'id' => $this->requiredId($payload['_actor_id'])],
                ));
            });
        }
        StudentTransfer::query()->whereKey($subject['id'])->update(['completed_at' => now()]);
        $this->events->publish(new TransferCompleted(tenant: $this->tenant, registry: $this->registry, payload: array_filter(array_intersect_key($subject, array_flip(['student_id', 'from_school_id', 'to_school_id', 'from_enrollment_id', 'to_enrollment_id'])), fn (mixed $value): bool => $value !== null) + ['transfer_id' => $subject['id']], actor: ['type' => 'user', 'id' => $this->requiredId($payload['_actor_id'])]));
        $this->notify(subject: $subject, edge: 'transfer.complete', schools: array_filter([$subject['from_school_id'], $subject['to_school_id']]));
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    public function cancel(array $subject, array $payload): void
    {
        if ($subject['to_enrollment_id'] !== null) {
            $date = $this->date($payload['left_at'] ?? now()->toDateString());
            $this->tenant->runFor(new TenantKey('school', $this->requiredId($subject['to_school_id'])), function () use ($subject, $date, $payload): void {
                $this->enrollments->closeSchoolEpisode(enrollmentId: $this->requiredId($subject['to_enrollment_id']), leftAt: $date, exitBasis: 'other', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
                StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $subject['student_id'])->where(column: 'is_active', operator: '=', value: true)->chunkById(count: 100, callback: function ($rows) use ($date, $payload): void {
                    foreach ($rows as $row) {
                        $this->enrollments->closeClassEnrollment(classEnrollmentId: $row->id, leftAt: $date, leftReason: 'withdrawal', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
                    }
                });
                EnrollmentLeave::query()->where(column: 'enrollment_id', operator: '=', value: $subject['to_enrollment_id'])->whereNull('ended_at')->chunkById(count: 100, callback: function ($rows) use ($date): void {
                    foreach ($rows as $leave) {
                        $this->enrollments->closeLeaveEpisode(leaveId: $leave->id, endedAt: $date);
                    }
                });
            });
        }
        $this->resolution(subject: $subject, payload: $payload);
        $this->notify(subject: $subject, edge: 'transfer.cancel', schools: array_filter([$subject['from_school_id'], $subject['to_school_id']]));
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<string, mixed>  $payload
     */
    private function resolution(array $subject, array $payload): void
    {
        $note = $payload['resolution_note'] ?? null;
        if ($note !== null && (! is_string($note) || mb_strlen($note) > 200)) {
            throw new LogicException('Причина ограничена 200 символами.');
        }
        StudentTransfer::query()->whereKey($subject['id'])->update(['resolution_note' => $note]);
    }

    /**
     * @param  TransferSubject  $subject
     * @param  array<int, string|null>  $schools
     */
    private function notify(array $subject, string $edge, array $schools, bool $includeInitiator = true): void
    {
        $notified = [];
        $payload = ['transfer_id' => $subject['id'], 'edge' => $edge];
        foreach (array_unique(array_filter($schools)) as $school) {
            /** @var list<string> $ids */
            $ids = $this->tenant->runFor(new TenantKey('school', $school), function () use ($school, $payload, $notified): array {
                $ids = array_values(array_diff($this->permissions()->actorIdsFor(permission: 'app.contingent.transfer.notify'), $notified));
                $this->notifications->notifyRecipients(userIds: $ids, payload: $payload, schoolId: $school);

                return $ids;
            });
            $notified = [...$notified, ...$ids];
        }
        if ($includeInitiator && ! in_array($subject['initiated_by'], $notified, true)) {
            $this->notifications->notifyRecipients(userIds: [$subject['initiated_by']], payload: $payload, schoolId: $this->requiredId($this->tenant->key()->storedId()));
        }
    }

    private function permissions(): SchoolPermissionReader
    {
        /** @var SchoolPermissionReader */
        return $this->container->make(SchoolPermissionReader::class);
    }

    private function requiredId(mixed $value): string
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new LogicException('Нужен UUID вовлечённого участника.');
        }

        return $value;
    }

    private function date(mixed $value): string
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat(format: '!Y-m-d', datetime: $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new LogicException('Нужна согласованная дата YYYY-MM-DD.');
        }

        return $value;
    }

    /** @param callable(): string $operation */
    private function attempt(string $edge, ?string $transferId, string $actorId, callable $operation): string
    {
        try {
            // D-22: the transfer FSM evaluates identity facts under its transaction; read the actor's first.
            $this->container->make(AccountReader::class)->prefetch([$actorId]);

            return $operation();
        } catch (LogicException $error) {
            // the chassis state machine already audits its own policy denial (R2); record each denial once.
            if ($error->getPrevious() instanceof StateMachinePolicyDenied) {
                throw $error;
            }
            $this->audit->write(new AuditRecord(action: $edge.'.denied', actorId: $actorId, schoolId: $this->tenant->key()->storedId(), objectType: 'transfer', objectId: $transferId, payload: ['category' => 'enrollment', 'result' => 'denied']));
            throw $error;
        }
    }
}
