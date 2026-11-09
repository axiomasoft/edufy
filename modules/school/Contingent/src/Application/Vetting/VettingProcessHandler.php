<?php

declare(strict_types=1);

namespace Contingent\Application\Vetting;

use Contingent\Application\Ports\Files\AttachFile;
use Contingent\Application\Ports\Files\ReplaceAttachments;
use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\PreparedFileBinding;
use Contingent\Contracts\PrescreenPort;
use Contingent\Contracts\VettingProcess;
use Contingent\Domain\Events\StaffVerificationResolved;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Infrastructure\Vetting\ApprovedVettingReader;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class VettingProcessHandler implements VettingProcess
{
    public function __construct(private StateMachinePort $machines, private PrescreenPort $prescreen, private AttachFile $files, private ReplaceAttachments $replaceAttachments, private ApprovedVettingReader $approvedVetting, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant, private ?PreparedFileBinding $binding = null) {}

    public function submit(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'vetting.submit', subjectType: 'vetting', payload: $payload, actorId: $actorId);
    }

    public function fastTrack(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'vetting.fast_track_from_existing', subjectType: 'vetting', payload: $payload, actorId: $actorId);
    }

    public function startPrescreen(string $verificationId): string
    {
        $verification = StaffVerification::query()->findOrFail($verificationId);
        $result = $this->prescreen->start(verification: $verification->attributesToArray());
        $this->fire(edge: 'vetting.start_prescreen', verificationId: $verificationId, payload: $result, actorId: null);
        $verdict = ($result['unconfigured'] ?? false) === true ? null : ($result['verdict'] ?? null);
        if ($verdict === 'hold' && (! is_string($result['case_id'] ?? null) || $result['case_id'] === '')) {
            $verdict = null;
        }

        return match ($verdict) {
            'allow' => $this->fire(edge: 'vetting.prescreen_allow', verificationId: $verificationId, payload: $result, actorId: null),
            'hold' => $this->fire(edge: 'vetting.prescreen_hold', verificationId: $verificationId, payload: $result, actorId: null),
            'reject' => $this->fire(edge: 'vetting.prescreen_reject', verificationId: $verificationId, payload: $result, actorId: null),
            default => $this->fire(
                edge: 'vetting.prescreen_allow',
                verificationId: $verificationId,
                payload: [
                    'verdict' => 'allow',
                    'review_notes' => 'Пре-скрин не завершён: нет сконфигурированного достоверного вердикта.',
                ],
                actorId: null,
            ),
        };
    }

    public function applyModerationResolution(string $verificationId, array $resolution): string
    {
        return match ($resolution['verdict'] ?? null) {
            'allow' => $this->fire(edge: 'vetting.prescreen_resolved_allow', verificationId: $verificationId, payload: $resolution, actorId: null),
            'reject' => $this->fire(edge: 'vetting.prescreen_resolved_reject', verificationId: $verificationId, payload: $resolution, actorId: null),
            default => throw new LogicException('Неизвестный вердикт резолюции пре-скрина.'),
        };
    }

    public function fire(string $edge, string $verificationId, array $payload, ?string $actorId): string
    {
        if ($edge !== 'vetting.approve') {
            return $this->machines->fire(edge: $edge, subjectType: 'vetting', subjectId: $verificationId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
        }
        $operationId = $payload['prepared_operation_id'] ?? null;
        if (! is_string($operationId) || $operationId === '') {
            return $this->machines->fire(edge: $edge, subjectType: 'vetting', subjectId: $verificationId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
        }
        $binding = $this->binding ?? app(PreparedFileBinding::class);
        $hash = $this->requestHash($payload, $verificationId, $operationId, $actorId);
        $stored = $binding->stored('staff_verification', $verificationId, $operationId, $hash);
        if ($stored !== null) {
            return $stored;
        }
        try {
            return $binding->retry(fn (): string => $this->machines->fire(
                edge: $edge,
                subjectType: 'vetting',
                subjectId: $verificationId,
                actorId: $actorId,
                payload: [...$payload, '_actor_id' => $actorId, '_request_hash' => $hash],
            ));
        } catch (LogicException $exception) {
            $stored = $binding->stored('staff_verification', $verificationId, $operationId, $hash);

            return $stored ?? throw $exception;
        }
    }

    /** @param array<string, mixed> $payload */
    public function submitAction(array $payload, ?string $actorId): string
    {
        $staff = SchoolStaff::query()->firstOrCreate(['user_id' => $payload['user_id'], 'school_id' => $payload['school_id']], ['position' => 'Teacher', 'hired_at' => now()->toDateString(), 'fired_at' => now()->toDateString(), 'is_active' => false]);
        // Submission deactivates an active membership, but must not rewrite an existing sanction/dismissal.
        // The predicate is checked under the UPDATE row lock, including when a sanction arrives concurrently.
        SchoolStaff::query()->whereKey($staff->id)->where('is_active', true)
            ->update(['is_active' => false, 'fired_at' => now()->toDateString()]);

        $verification = StaffVerification::query()->create(['school_id' => $staff->school_id, 'school_staff_id' => $staff->id, 'documents' => $payload['documents'] ?? null]);
        $fileIds = $payload['document_file_ids'] ?? [];
        if (! is_array($fileIds)) {
            throw new LogicException('Идентификаторы вложений должны быть массивом.');
        }
        foreach ($fileIds as $fileId) {
            if (is_string($fileId)) {
                $this->files->attach(fileId: $fileId, attachableType: StaffVerification::class, attachableId: $verification->id);
            }
        }

        return $verification->id;
    }

    /** @param array<string, mixed> $payload */
    public function fastTrackAction(array $payload, ?string $actorId): string
    {
        $staff = SchoolStaff::query()->firstOrCreate(['user_id' => $payload['user_id'], 'school_id' => $payload['school_id']], ['position' => 'Teacher', 'hired_at' => now()->toDateString(), 'fired_at' => now()->toDateString(), 'is_active' => false]);
        $source = $this->approvedVetting->forApplicantOutsideSchool(userId: TypedArray::string($payload, 'user_id'), schoolId: $staff->school_id)
            ?? throw new LogicException('Не найдена подтверждённая верификация в другой школе.');

        return StaffVerification::query()->create(['school_id' => $staff->school_id, 'school_staff_id' => $staff->id, 'status' => 'in_review', 'reused_from_verification_id' => $source->id, 'documents' => $source->documents])->id;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function startPrescreenAction(array $subject, array $payload): void
    {
        StaffVerification::query()->whereKey(TypedArray::string($subject, 'id'))->update(['request_id' => $payload['request_id'] ?? null]);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function hold(array $subject, array $payload): void
    {
        StaffVerification::query()->whereKey(TypedArray::string($subject, 'id'))->update(['case_id' => $payload['case_id'] ?? null]);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function notes(array $subject, array $payload): void
    {
        $updates = ['review_notes' => $this->notesFrom($payload)];
        if (is_string($payload['content_out'] ?? null)) {
            $updates['prescreen_content'] = $payload['content_out'];
        }

        StaffVerification::query()->whereKey(TypedArray::string($subject, 'id'))->update($updates);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function resubmit(array $subject, array $payload): void
    {
        $documents = $payload['documents'] ?? null;
        if ($documents !== null && ! is_array($documents)) {
            throw new LogicException('Документы повторной подачи должны быть массивом.');
        }
        $fileIds = $payload['document_file_ids'] ?? [];
        if (! is_array($fileIds) || array_filter($fileIds, fn (mixed $fileId): bool => ! is_string($fileId)) !== []) {
            throw new LogicException('Идентификаторы вложений повторной подачи должны быть строками.');
        }

        DB::transaction(function () use ($subject, $documents, $fileIds): void {
            $verificationId = TypedArray::string($subject, 'id');
            $updates = ['request_id' => null, 'case_id' => null, 'prescreen_content' => null];
            if ($documents !== null) {
                $updates['documents'] = $documents;
            }
            StaffVerification::query()->whereKey($verificationId)->update($updates);

            $normalizedFileIds = TypedArray::stringList($fileIds);

            $this->replaceAttachments->replace(
                attachableType: StaffVerification::class,
                attachableId: $verificationId,
                fileIds: $normalizedFileIds,
            );
        });
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function approve(array $subject, array $payload): void
    {
        $this->resolve(subject: $subject, payload: $payload, active: true);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function reject(array $subject, array $payload): void
    {
        $this->resolve(subject: $subject, payload: $payload, active: false);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function withdraw(array $subject, array $payload): void
    {
        StaffVerification::query()->whereKey(TypedArray::string($subject, 'id'))->update(['resolved_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function resolve(array $subject, array $payload, bool $active): void
    {
        $actorId = $payload['_actor_id'] ?? null;
        if (! is_string($actorId)) {
            throw new LogicException('Требуется проверяющий.');
        }
        SchoolStaff::query()->whereKey(TypedArray::string($subject, 'school_staff_id'))->update(['is_active' => $active, 'fired_at' => $active ? null : now()->toDateString()]);
        StaffVerification::query()->whereKey(TypedArray::string($subject, 'id'))->update(['reviewed_by' => $actorId, 'review_notes' => $payload['review_notes'] ?? null, 'resolved_at' => now()]);
        if ($active) {
            $this->bindPrepared($subject, $payload, $actorId);
        }
        $staff = SchoolStaff::query()->whereKey(TypedArray::string($subject, 'school_staff_id'))->firstOrFail();
        $this->events->publish(new StaffVerificationResolved(tenant: $this->tenant, registry: $this->registry, payload: ['user_id' => $staff->user_id, 'school_staff_id' => $staff->id, 'verification_id' => TypedArray::string($subject, 'id'), 'status' => $active ? 'approved' : 'rejected'], actor: ['type' => 'user', 'id' => $actorId]));
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function bindPrepared(array $subject, array $payload, string $actorId): void
    {
        $operationId = $payload['prepared_operation_id'] ?? null;
        if (! is_string($operationId) || $operationId === '') {
            return;
        }
        if (! is_int($payload['expected_revision'] ?? null) || ! is_string($payload['_request_hash'] ?? null)) {
            throw new LogicException('Approval binding requires a revision and request hash.');
        }
        $schoolId = $subject['school_id'] ?? null;
        ($this->binding ?? app(PreparedFileBinding::class))->commit(
            actorId: $actorId,
            objectType: 'staff_verification',
            objectId: TypedArray::string($subject, 'id'),
            scopeType: 'school',
            scopeId: is_string($schoolId) ? $schoolId : null,
            operationId: $operationId,
            expectedRevision: $payload['expected_revision'],
            requestHash: $payload['_request_hash'],
        );
    }

    /** @param array<string, mixed> $payload */
    private function requestHash(array $payload, string $objectId, string $operationId, ?string $actorId): string
    {
        $given = $payload['request_hash'] ?? null;
        if (is_string($given) && preg_match('/^[0-9a-f]{64}$/', $given) === 1) {
            return $given;
        }
        $revision = is_int($payload['expected_revision'] ?? null) ? (string) $payload['expected_revision'] : '';

        return hash('sha256', 'vetting.approve|'.$objectId.'|'.$operationId.'|'.$revision.'|'.($actorId ?? ''));
    }

    /** @param array<string, mixed> $payload */
    private function notesFrom(array $payload): ?string
    {
        if (is_string($payload['review_notes'] ?? null)) {
            return $payload['review_notes'];
        }

        if (is_array($payload['reasons'] ?? null)) {
            return implode("\n", array_filter($payload['reasons'], 'is_string')) ?: null;
        }

        return null;
    }
}
