<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Clients\School;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Showcase\Application\Ports\School\EnrollmentData;
use Showcase\Application\Ports\School\EnrollmentService;

/** One activation attempt; unknown outcomes must never be retried under a new intent automatically. */
final readonly class HttpEnrollmentService implements EnrollmentService
{
    /**
     * @param  WireClient|Closure(): WireClient  $client
     * @param  null|Closure(string, ?string): CallContext  $context
     */
    public function __construct(private WireClient|Closure $client, private TenantContext $tenant, private ?Closure $context = null) {}

    public function activate(
        string $studentId,
        string $schoolId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
        ?string $operationId = null,
    ): EnrollmentData {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('School enrollment activation requires no enclosing transaction.');
        }
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        foreach ([$studentId, $actorId, $classId, $entryOrderId, $operationId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:invalid:not_applied');
            }
        }
        $context = $this->context === null
            ? new CallContext($operationId ?? CallContext::uuid(), CallContext::uuid(), [
                'type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'enrollment.activate',
            ]) : ($this->context)($schoolId, $operationId);
        if ($operationId !== null && $context->operationId !== $operationId) {
            throw new CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:operation_mismatch:not_applied');
        }
        if ($context->scope !== ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'enrollment.activate']) {
            throw new CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:scope_mismatch');
        }
        $client = $this->client instanceof WireClient ? $this->client : ($this->client)();
        $reply = $client->call('school.enrollment.activate', [
            'student_id' => $studentId, 'school_id' => $schoolId, 'education_form' => $educationForm,
            'enrolled_at' => $enrolledAt, 'actor_id' => $actorId, 'class_id' => $classId, 'entry_order_id' => $entryOrderId,
        ], $context);
        $data = $reply->data['result'] ?? null;
        if (! $reply->ok() || $reply->pending() || ! is_array($data)) {
            throw new CapabilityUnavailable('public.school.enrollment_service.activate', 'school',
                'wire:'.($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }
        if (! Str::isUuid($data['enrollment_id'] ?? '') || ($data['student_id'] ?? null) !== $studentId
            || ($data['school_id'] ?? null) !== $schoolId || ($data['education_form'] ?? null) !== $educationForm
            || ($data['enrolled_at'] ?? null) !== $enrolledAt || ($data['entry_basis'] ?? '') === ''
            || (isset($data['class_enrollment_id']) && ! Str::isUuid($data['class_enrollment_id'])) || ($classId !== null && ($data['class_enrollment_id'] ?? null) === null)) {
            throw new CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:contract_violation:unknown');
        }

        return new EnrollmentData(
            $data['enrollment_id'], $data['student_id'], $data['school_id'], $data['education_form'],
            $data['entry_basis'], $data['enrolled_at'], $data['class_enrollment_id'] ?? null,
        );
    }
}
