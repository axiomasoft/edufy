<?php

declare(strict_types=1);

namespace Clubs\Application\Vetting;

use Clubs\Contracts\ClubVettingProcess;
use Clubs\Domain\Events\ClubStaffVerificationResolved;
use Clubs\Domain\Events\ClubStaffVerificationUpdated;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Infrastructure\Vetting\ApprovedClubVerificationReader;
use Contingent\Contracts\ApprovedStaffVerificationReader;
use Contingent\Contracts\PrescreenPort;
use Files\Contracts\ReplaceAttachments;
use Illuminate\Support\Str;
use LogicException;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;
use Throwable;

final readonly class ClubVettingProcessHandler implements ClubVettingProcess
{
    public function __construct(
        private StateMachinePort $machines,
        private PrescreenPort $prescreen,
        private ReplaceAttachments $files,
        private ApprovedClubVerificationReader $clubs,
        private ApprovedStaffVerificationReader $teachers,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function submit(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'club_vetting.submit', subjectType: 'club_vetting', payload: $payload, actorId: $actorId);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function fastTrack(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'club_vetting.fast_track_from_existing', subjectType: 'club_vetting', payload: $payload, actorId: $actorId);
    }

    public function startPrescreen(string $verificationId): string
    {
        // Reserve a generation before provider work, without holding the DB lock
        // across the call. An old response cannot match a subsequent resubmission.
        $generation = (string) Str::uuid7();
        $this->fire(edge: 'club_vetting.start_prescreen', verificationId: $verificationId, payload: ['request_id' => $generation], actorId: null);
        $verification = ClubStaffVerification::query()->findOrFail($verificationId);
        try {
            $result = $this->prescreen->start(verification: $verification->attributesToArray());
        } catch (Throwable) {
            $result = ['unconfigured' => true];
        }
        $result['request_id'] ??= $generation;
        $result['_expected_request_id'] = $generation;
        $verdict = ($result['unconfigured'] ?? false) === true ? null : ($result['verdict'] ?? null);
        if ($verdict === 'hold' && (! is_string($result['case_id'] ?? null) || $result['case_id'] === '')) {
            $verdict = null;
        }

        return match ($verdict) {
            'allow' => $this->fire(edge: 'club_vetting.prescreen_allow', verificationId: $verificationId, payload: $result, actorId: null),
            'hold' => $this->fire(edge: 'club_vetting.prescreen_hold', verificationId: $verificationId, payload: $result, actorId: null),
            'reject' => $this->fire(edge: 'club_vetting.prescreen_reject', verificationId: $verificationId, payload: $result, actorId: null),
            default => $this->fire(edge: 'club_vetting.prescreen_allow', verificationId: $verificationId, payload: ['_incomplete' => true, '_expected_request_id' => $generation, 'review_notes' => 'Пре-скрин не завершён: нет сконфигурированного достоверного вердикта.'], actorId: null),
        };
    }

    /**
     * @param  array<string, mixed>  $resolution
     */
    public function applyModerationResolution(string $verificationId, array $resolution): string
    {
        return match ($resolution['verdict'] ?? null) {
            'allow' => $this->fire(edge: 'club_vetting.prescreen_resolved_allow', verificationId: $verificationId, payload: $resolution, actorId: null),
            'reject' => $this->fire(edge: 'club_vetting.prescreen_resolved_reject', verificationId: $verificationId, payload: $resolution, actorId: null),
            default => $this->fire(edge: 'club_vetting.prescreen_resolved_allow', verificationId: $verificationId, payload: [...$resolution, '_incomplete' => true, 'review_notes' => 'Пре-скрин не завершён: неизвестная резолюция.'], actorId: null),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function fire(string $edge, string $verificationId, array $payload, ?string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'club_vetting', subjectId: $verificationId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function submitAction(array $payload, ?string $actorId): string
    {
        $staff = $this->staffForSubmission($payload);
        $verification = ClubStaffVerification::query()->create(['school_id' => $staff->school_id, 'club_staff_id' => $staff->id, 'documents' => $this->documents($payload)]);
        $this->files->replace(attachableType: ClubStaffVerification::class, attachableId: $verification->id, fileIds: $this->fileIds($payload));
        $this->emit(subject: $verification->attributesToArray(), status: 'submitted', actorId: $actorId);

        return $verification->id;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function fastTrackAction(array $payload, ?string $actorId): string
    {
        $staff = $this->staffForSubmission($payload);
        $clubSource = $this->clubs->forApplicantOutsideClub(userId: $staff->user_id, clubId: $staff->club_id);
        $teacherSource = $clubSource === null && $staff->school_id !== null
            ? $this->teachers->forUserInSchool(userId: $staff->user_id, schoolId: $staff->school_id) : null;
        if ($clubSource === null && $teacherSource === null) {
            throw new LogicException('Нет approved-источника другой секции или учителя своей школы.');
        }
        $verification = ClubStaffVerification::query()->create([
            'school_id' => $staff->school_id, 'club_staff_id' => $staff->id, 'status' => 'in_review',
            'reused_from_verification_id' => $clubSource, 'reused_from_staff_verification_id' => $teacherSource?->verificationId,
        ]);
        $this->emit(subject: $verification->attributesToArray(), status: 'in_review', actorId: $actorId);

        return $verification->id;
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function startPrescreenAction(array $subject, array $payload): void
    {
        ClubStaffVerification::query()->whereKey($subject['id'])->update(['request_id' => $payload['request_id'] ?? null, 'case_id' => null]);
        $this->emit(subject: $subject, status: 'prescreen', actorId: null);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function hold(array $subject, array $payload): void
    {
        ClubStaffVerification::query()->whereKey($subject['id'])->update(['case_id' => $payload['case_id'], 'request_id' => $payload['request_id'] ?? $subject['request_id']]);
        $this->emit(subject: $subject, status: 'prescreen_hold', actorId: null);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function notes(array $subject, array $payload, string $status): void
    {
        $notes = $payload['review_notes'] ?? null;
        if (! is_string($notes) && is_array($payload['reasons'] ?? null)) {
            $notes = implode("\n", array_filter($payload['reasons'], 'is_string')) ?: null;
        }
        $updates = ['review_notes' => is_string($notes) ? $notes : null];
        if (isset($payload['_expected_request_id'], $payload['request_id'])) {
            $updates['request_id'] = $payload['request_id'];
        }
        if (is_string($payload['content_out'] ?? null)) {
            $updates['prescreen_content'] = $payload['content_out'];
        }
        ClubStaffVerification::query()->whereKey($subject['id'])->update($updates);
        $this->emit(subject: $subject, status: $status, actorId: $this->actorId($payload));
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function resubmit(array $subject, array $payload): void
    {
        $updates = ['request_id' => null, 'case_id' => null, 'prescreen_content' => null, 'review_notes' => null];
        if (array_key_exists('documents', $payload)) {
            $updates['documents'] = $this->documents($payload);
        }
        ClubStaffVerification::query()->whereKey($subject['id'])->update($updates);
        $this->files->replace(attachableType: ClubStaffVerification::class, attachableId: $this->requiredString($subject, 'id'), fileIds: $this->fileIds($payload));
        $this->emit(subject: $subject, status: 'submitted', actorId: $this->actorId($payload));
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function resolve(array $subject, array $payload, string $status, string $kind): void
    {
        $staff = ClubStaff::query()->whereKey($subject['club_staff_id'])->lockForUpdate()->firstOrFail();
        $actorId = $this->actorId($payload);
        if ($status === 'approved') {
            $staff->forceFill(['verification_id' => $subject['id']])->save();
        }
        ClubStaffVerification::query()->whereKey($subject['id'])->update(['reviewed_by' => $kind === 'withdrawn' ? null : $actorId, 'review_notes' => $payload['review_notes'] ?? null, 'resolved_at' => now()]);
        $this->emit(subject: $subject, status: $status, actorId: $actorId, resolutionKind: $kind);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function staffForSubmission(array $payload): ClubStaff
    {
        // Lock the owning club before finding/creating staff: concurrent first
        // submissions cannot create two staff rows and evade the partial unique.
        $club = Club::query()->whereKey($payload['club_id'])->lockForUpdate()->firstOrFail();
        $schoolId = $club->getAttribute('school_id');
        if ($schoolId !== null && ! is_string($schoolId)) {
            throw new LogicException('Секция не содержит корректный school UUID.');
        }
        $this->tenant->assertSchool($schoolId);
        $staff = ClubStaff::query()->where('club_id', $club->id)->where('user_id', $payload['user_id'])->orderByDesc('is_active')->orderByDesc('id')->lockForUpdate()->first();
        if ($staff === null) {
            $staff = ClubStaff::query()->create(['school_id' => $schoolId, 'club_id' => $club->id, 'user_id' => $payload['user_id'], 'role' => 'leader', 'is_active' => true, 'started_at' => now()->toDateString(), 'ended_at' => null]);
        }
        if ($staff->school_id !== $schoolId) {
            throw new LogicException('Tenant строки staff не соответствует секции.');
        }

        return $staff;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>|null
     */
    private function documents(array $payload): ?array
    {
        $documents = $payload['documents'] ?? null;
        if ($documents !== null && ! is_array($documents)) {
            throw new LogicException('Документы должны быть массивом.');
        }

        return $documents;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<string>
     */
    private function fileIds(array $payload): array
    {
        $ids = $payload['document_file_ids'] ?? [];
        if (! is_array($ids)) {
            throw new LogicException('Вложения должны быть массивом UUID.');
        }
        $result = [];
        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('Вложения должны быть массивом UUID.');
            }
            $result[] = $id;
        }

        return $result;
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    private function emit(array $subject, string $status, ?string $actorId, ?string $resolutionKind = null): void
    {
        $staff = ClubStaff::query()->whereKey($subject['club_staff_id'])->firstOrFail();
        $this->tenant->assertSchool($staff->school_id);
        $payload = ['user_id' => $staff->user_id, 'club_id' => $staff->club_id, 'club_staff_id' => $staff->id, 'verification_id' => $subject['id'], 'status' => $status];
        $actor = $actorId === null || $actorId === 'system' ? ['type' => 'system', 'id' => null] : ['type' => 'user', 'id' => $actorId];
        $event = $resolutionKind === null
            ? new ClubStaffVerificationUpdated(tenant: $this->tenant, registry: $this->registry, payload: $payload, actor: $actor)
            : new ClubStaffVerificationResolved(tenant: $this->tenant, registry: $this->registry, payload: [...$payload, 'resolution_kind' => $resolutionKind], actor: $actor);
        $this->events->publish($event);
    }

    /** @param array<array-key, mixed> $payload */
    private function actorId(array $payload): ?string
    {
        $id = $payload['_actor_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    /** @param array<array-key, mixed> $attributes */
    private function requiredString(array $attributes, string $key): string
    {
        $value = $attributes[$key] ?? null;
        if (! is_string($value)) {
            throw new LogicException('В заявке отсутствует строковый идентификатор.');
        }

        return $value;
    }
}
