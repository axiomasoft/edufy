<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\TenantContext;
use SchoolOrg\Contracts\ClassGroupMembershipWriter;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;

final readonly class ClassGroupMembershipEloquentWriter implements ClassGroupMembershipWriter
{
    public function __construct(private TenantContext $tenant) {}

    public function assign(string $groupId, string $studentId, string $joinedAt): string
    {
        return DB::transaction(function () use ($groupId, $studentId, $joinedAt): string {
            $group = ClassGroup::query()->whereKey($groupId)->lockForUpdate()->firstOrFail();
            $this->assertAvailable(group: $group, studentId: $studentId);

            return ClassGroupMember::query()->create([
                'school_id' => $group->school_id,
                'group_id' => $group->id,
                'student_id' => $studentId,
                'joined_at' => $joinedAt,
            ])->id;
        });
    }

    public function unassign(string $membershipId, string $leftAt): void
    {
        DB::transaction(function () use ($membershipId, $leftAt): void {
            $member = ClassGroupMember::query()->whereKey($membershipId)->lockForUpdate()->firstOrFail();
            if ($member->left_at !== null) {
                throw new LogicException('Group membership is already closed.');
            }
            $member->update(['left_at' => $leftAt]);
        });
    }

    public function reassign(string $membershipId, string $groupId, string $leftAt, string $joinedAt): string
    {
        return DB::transaction(function () use ($membershipId, $groupId, $leftAt, $joinedAt): string {
            $member = ClassGroupMember::query()->whereKey($membershipId)->lockForUpdate()->firstOrFail();
            if ($member->left_at !== null) {
                throw new LogicException('Group membership is already closed.');
            }
            $group = ClassGroup::query()->whereKey($groupId)->lockForUpdate()->firstOrFail();
            $source = ClassGroup::query()->whereKey($member->group_id)->lockForUpdate()->firstOrFail();
            if ($source->school_id !== $group->school_id || $source->class_id !== $group->class_id || $source->kind !== $group->kind) {
                throw new LogicException('Group reassignment must stay within the same school, class, and kind.');
            }
            $this->assertAvailable(group: $group, studentId: $member->student_id, exceptMembershipId: $member->id);
            $member->update(['left_at' => $leftAt]);

            return ClassGroupMember::query()->create([
                'school_id' => $group->school_id,
                'group_id' => $group->id,
                'student_id' => $member->student_id,
                'joined_at' => $joinedAt,
            ])->id;
        });
    }

    public function canAssign(string $groupId, string $studentId): bool
    {
        $group = ClassGroup::query()->whereKey($groupId)->first();

        return $group !== null && $group->is_active && ! $this->hasActiveMembership(group: $group, studentId: $studentId);
    }

    public function canReassign(string $membershipId, string $groupId): bool
    {
        $member = ClassGroupMember::query()->whereKey($membershipId)->whereNull('left_at')->first();
        $group = ClassGroup::query()->whereKey($groupId)->first();
        if ($member === null || $group === null || ! $group->is_active) {
            return false;
        }

        $source = ClassGroup::query()->whereKey($member->group_id)->first();

        return $source !== null
            && $source->school_id === $group->school_id
            && $source->class_id === $group->class_id
            && $source->kind === $group->kind
            && ! $this->hasActiveMembership(group: $group, studentId: $member->student_id, exceptMembershipId: $member->id);
    }

    public function activeMembershipIds(string $studentId, string $classId): array
    {
        $groupTable = (new ClassGroup)->getTable();
        $memberTable = (new ClassGroupMember)->getTable();

        return ClassGroupMember::query()
            ->join($groupTable, $groupTable.'.id', '=', $memberTable.'.group_id')
            ->where($memberTable.'.student_id', $studentId)
            ->whereNull($memberTable.'.left_at')
            ->where($groupTable.'.class_id', $classId)
            ->where($groupTable.'.school_id', $this->tenant->schoolId())
            ->pluck($memberTable.'.id')
            ->all();
    }

    private function assertAvailable(ClassGroup $group, string $studentId, ?string $exceptMembershipId = null): void
    {
        if ($this->hasActiveMembership(group: $group, studentId: $studentId, exceptMembershipId: $exceptMembershipId)) {
            throw new LogicException('Student already belongs to this class group kind.');
        }
    }

    private function hasActiveMembership(ClassGroup $group, string $studentId, ?string $exceptMembershipId = null): bool
    {
        if ($group->kind === null || $group->class_id === null) {
            return false;
        }

        $groupTable = (new ClassGroup)->getTable();
        $memberTable = (new ClassGroupMember)->getTable();
        $query = ClassGroupMember::query()
            ->join($groupTable, $groupTable.'.id', '=', $memberTable.'.group_id')
            ->where($memberTable.'.student_id', $studentId)
            ->whereNull($memberTable.'.left_at')
            ->where($groupTable.'.class_id', $group->class_id)
            ->where($groupTable.'.kind', $group->kind)
            ->where($groupTable.'.school_id', $group->school_id);

        if ($exceptMembershipId !== null) {
            $query->where($memberTable.'.id', '!=', $exceptMembershipId);
        }

        return $query->exists();
    }
}
