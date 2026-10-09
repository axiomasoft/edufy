<?php

declare(strict_types=1);

namespace Contingent\Application\EducationForm;

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EducationFormProcess;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Events\EducationFormChanged;
use Contingent\Domain\Models\StudentEnrollment;
use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class EducationFormProcessHandler implements EducationFormProcess
{
    public function __construct(
        private StateMachinePort $machines,
        private EnrollmentService $enrollments,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $enrollmentId, array $payload, string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'education_form', subjectId: $enrollmentId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function change(array $subject, array $payload): void
    {
        $this->set(subject: $subject, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function alternative(array $subject, array $payload): void
    {
        $date = $this->date($payload);
        StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: TypedArray::string($subject, 'student_id'))->where(column: 'school_id', operator: '=', value: TypedArray::string($subject, 'school_id'))->where(column: 'is_active', operator: '=', value: true)->each(function (StudentEnrollment $row) use ($date, $payload): void {
            $this->enrollments->closeClassEnrollment(classEnrollmentId: $row->id, leftAt: $date, leftReason: 'form_change', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
        });
        $this->set(subject: $subject, payload: $payload);
        $this->machines->create(edge: 'form.attestation_open', subjectType: 'attestation', payload: ['student_id' => TypedArray::string($subject, 'student_id'), 'school_id' => TypedArray::string($subject, 'school_id'), 'class_id' => $this->class($payload), 'transitioned_at' => $date, 'order_id' => $payload['order_id'] ?? $payload['entry_order_id'] ?? null], actorId: $this->actor($payload));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function regular(array $subject, array $payload): void
    {
        $date = $this->date($payload);
        $attestation = StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: TypedArray::string($subject, 'student_id'))->where(column: 'school_id', operator: '=', value: TypedArray::string($subject, 'school_id'))->where(column: 'is_active', operator: '=', value: true)->firstOrFail();
        $this->machines->fire(edge: 'form.attestation_close', subjectType: 'attestation', subjectId: $attestation->id, actorId: $this->actor($payload), payload: ['transitioned_at' => $date, 'order_id' => $payload['order_id'] ?? $payload['exit_order_id'] ?? null]);
        $this->set(subject: $subject, payload: [...$payload, 'education_form' => 'full_time']);
        $this->enrollments->openClassEnrollment(studentId: TypedArray::string($subject, 'student_id'), schoolId: TypedArray::string($subject, 'school_id'), classId: $this->class($payload), enrolledAt: $date, entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
    }

    /** @param array<string, mixed> $payload */
    public function openAttestation(array $payload, ?string $actorId): string
    {
        return $this->enrollments->openClassEnrollment(studentId: $this->id($payload, 'student_id'), schoolId: $this->id($payload, 'school_id'), classId: $this->class($payload), enrolledAt: $this->date($payload), entryOrderId: TypedArray::optionalString($payload, 'entry_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function closeAttestation(array $subject, array $payload): void
    {
        $this->enrollments->closeClassEnrollment(classEnrollmentId: TypedArray::string($subject, 'id'), leftAt: $this->date($payload), leftReason: 'attestation_end', exitOrderId: TypedArray::optionalString($payload, 'exit_order_id') ?? TypedArray::optionalString($payload, 'order_id'));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function set(array $subject, array $payload): void
    {
        $form = $payload['education_form'] ?? null;
        if (! is_string($form)) {
            throw new LogicException('Требуется форма обучения.');
        }
        $this->enrollments->changeEducationForm(enrollmentId: TypedArray::string($subject, 'id'), educationForm: $form);
        $this->events->publish(new EducationFormChanged(tenant: $this->tenant, registry: $this->registry, payload: ['student_id' => TypedArray::string($subject, 'student_id'), 'enrollment_id' => TypedArray::string($subject, 'id'), 'from_form' => TypedArray::string($subject, 'education_form'), 'to_form' => $form], actor: ['type' => 'user', 'id' => $this->actor($payload)]));
    }

    /** @param array<string, mixed> $payload */
    private function date(array $payload): string
    {
        $value = $payload['transitioned_at'] ?? null;
        if (! is_string($value) || ! preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) {
            throw new LogicException('Нужна дата YYYY-MM-DD.');
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private function class(array $payload): string
    {
        return $this->id($payload, 'class_id');
    }

    /** @param array<string, mixed> $payload */
    private function id(array $payload, string $key): string
    {
        if (! is_string($payload[$key] ?? null)) {
            throw new LogicException('Требуется UUID носителя.');
        }

        return $payload[$key];
    }

    /** @param array<string, mixed> $payload */
    private function actor(array $payload): string
    {
        return $this->id($payload, '_actor_id');
    }
}
