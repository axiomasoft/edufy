<?php

declare(strict_types=1);

namespace Clubs\Application\Membership;

use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Events\ClubMembershipChanged;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Identity\Contracts\ParentRelationshipReader;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ClubMembershipWriter implements ClubMembershipService
{
    public function __construct(private StateMachinePort $machines, private ParentRelationshipReader $parents, private EventBus $events, private EventRegistry $registry, private TenantContext $tenant, private AuditPort $audit) {}

    public function request(string $clubId, string $studentId, string $createdBy): string
    {
        return $this->machines->create(edge: 'club.request', subjectType: 'club', payload: ['club_id' => $clubId, 'student_id' => $studentId, 'created_by' => $createdBy], actorId: $createdBy);
    }

    /** @param array<string, mixed> $payload */
    public function requestAction(array $payload, ?string $actorId): string
    {
        $clubId = $this->stringField(data: $payload, key: 'club_id');
        $studentId = $this->stringField(data: $payload, key: 'student_id');
        $club = Club::query()->findOrFail($clubId);
        $clubKey = ModelSnapshot::scalarKeyString(model: $club);
        $schoolId = $club->getAttribute('school_id');

        if ($schoolId !== null && ! is_string($schoolId)) {
            throw new LogicException('Club identifiers must be UUID strings.');
        }

        $membershipId = ClubMember::query()->create([
            'club_id' => $clubKey,
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'status' => 'pending',
            'created_by' => $actorId,
        ])->getKey();

        if (! is_string($membershipId)) {
            throw new LogicException('Club membership identifier must be a UUID string.');
        }

        $this->emit(membershipId: $membershipId, clubId: $clubKey, studentId: $studentId, status: 'pending', actorId: $actorId);

        return $membershipId;
    }

    public function activate(string $membershipId, string $actorId): void
    {
        $this->fire(edge: 'club.activate', membershipId: $membershipId, actorId: $actorId);
    }

    public function reject(string $membershipId, string $actorId, ?string $reason = null): void
    {
        $this->fire(edge: 'club.reject', membershipId: $membershipId, actorId: $actorId, payload: ['reason' => $reason]);
    }

    public function withdraw(string $membershipId, string $actorId): void
    {
        $this->fire(edge: 'club.withdraw', membershipId: $membershipId, actorId: $actorId);
    }

    public function leave(string $membershipId, string $actorId): void
    {
        $this->fire(edge: 'club.leave', membershipId: $membershipId, actorId: $actorId);
    }

    public function remove(string $membershipId, string $actorId, ?string $reason = null): void
    {
        $this->fire(edge: 'club.remove', membershipId: $membershipId, actorId: $actorId, payload: ['reason' => $reason]);
    }

    public function closeByProcess(string $studentId, string $schoolId, string $eventName): int
    {
        $ids = ModelSnapshot::stringList(ClubMember::query()->where('student_id', $studentId)->where('school_id', $schoolId)->whereIn('status', ['pending', 'active'])->lockForUpdate()->pluck('id')->all());
        foreach ($ids as $id) {
            $this->fire(edge: 'club.close_by_process', membershipId: $id, actorId: null, payload: ['reason' => "закрыто процессом {$eventName}"]);
        }

        return count($ids);
    }

    public function recordParentApproval(string $membershipId, string $parentId): void
    {
        DB::transaction(function () use ($membershipId, $parentId): void {
            $member = ClubMember::query()->lockForUpdate()->findOrFail($membershipId);
            if ($member->status->value !== 'pending' || ! in_array($member->student_id, $this->parents->childrenAmong($parentId, [$member->student_id]), true)) {
                throw new LogicException('Pending membership and parent relationship are required.');
            }
            $member->forceFill(['parent_approved_by' => $parentId, 'parent_approved_at' => now()])->save();
            $this->audit->write(new AuditRecord(action: 'club.parent_approved', actorId: $parentId, schoolId: $member->school_id, objectType: 'club', objectId: $member->id));
        });
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function transitionAction(string $kind, array $subject, array $payload): void
    {
        $updates = match ($kind) {
            'activate' => ['joined_at' => now()],
            'reject', 'remove', 'close' => ['left_at' => now(), 'reason' => $payload['reason'] ?? null],
            'withdraw', 'leave' => ['left_at' => now()],
            default => throw new LogicException("Unsupported club membership transition [{$kind}]."),
        };
        ClubMember::query()->whereKey($this->stringField(data: $subject, key: 'id'))->update($updates);
        $status = $this->transitionStatus(kind: $kind);
        $this->emit(
            membershipId: $this->stringField(data: $subject, key: 'id'),
            clubId: $this->stringField(data: $subject, key: 'club_id'),
            studentId: $this->stringField(data: $subject, key: 'student_id'),
            status: $status,
            actorId: null,
        );
    }

    /** @param array<string, mixed> $payload */
    private function fire(string $edge, string $membershipId, ?string $actorId, array $payload = []): void
    {
        $this->machines->fire(edge: $edge, subjectType: 'club', subjectId: $membershipId, actorId: $actorId, payload: $payload);
    }

    private function emit(string $membershipId, string $clubId, string $studentId, string $status, ?string $actorId): void
    {
        $this->events->publish(new ClubMembershipChanged(
            tenant: $this->tenant, registry: $this->registry,
            payload: ['membership_id' => $membershipId, 'club_id' => $clubId, 'student_id' => $studentId, 'status' => $status],
            actor: $actorId === null ? ['type' => 'system', 'id' => null] : ['type' => 'user', 'id' => $actorId],
        ));
    }

    private function transitionStatus(string $kind): string
    {
        return match ($kind) {
            'activate' => 'active',
            'reject' => 'rejected',
            'withdraw', 'leave', 'close' => 'left',
            'remove' => 'removed',
            default => throw new LogicException("Unsupported club membership transition [{$kind}]."),
        };
    }

    /** @param array<string, mixed> $data */
    private function stringField(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new LogicException("Club membership field [{$key}] must be a non-empty string.");
        }

        return $value;
    }
}
