<?php

declare(strict_types=1);

namespace Journal\Application\Sessions;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\PlannedSession;
use Journal\Contracts\SessionWriteResult;
use Journal\Domain\Models\ClassSession;
use LogicException;
use SchoolOrg\Contracts\ScheduleSource;
use Timetable\Contracts\ScheduleSlots;

final readonly class SynchronizeSessions
{
    public function __construct(private TenantContext $tenant, private ScheduleSource $source, private ScheduleSlots $slots) {}

    /**
     * @param  list<PlannedSession>  $candidates
     */
    public function synchronize(string $schoolId, string $date, array $candidates): SessionWriteResult
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($this->tenant->key()->storedId() !== $schoolId || DB::transactionLevel() < 1) {
            throw new LogicException('Сессии записываются в школьном контексте внутри транзакции материализации.');
        }
        DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['timetable:'.$schoolId.':'.$date]);
        $audiences = [];
        foreach (array_chunk(array_map(fn (PlannedSession $row): string => $row->classSubjectId, $candidates), 200) as $ids) {
            $audiences += $this->source->audiences(subjectIds: $ids);
        }
        foreach (array_chunk($candidates, 200) as $batch) {
            $this->slots->assertAvailable(
                periodIds: array_values(array_filter(array_map(fn (PlannedSession $row): ?string => $row->periodId, $batch))),
                entryIds: array_values(array_filter(array_map(fn (PlannedSession $row): ?string => $row->timetableEntryId, $batch))),
            );
        }
        $this->source->assertRooms(roomIds: array_values(array_filter(array_map(fn (PlannedSession $row): ?string => $row->roomId, $candidates))));
        $created = $updated = $cancelled = $removed = $skipped = 0;
        $desired = [];
        foreach ($candidates as $candidate) {
            $audience = $audiences[$candidate->classSubjectId] ?? null;
            if ($audience === null || $audience->classId !== $candidate->classId || $audience->groupId !== $candidate->groupId
                || ! in_array($candidate->status, ['planned', 'cancelled'], true)
                || ! in_array($candidate->deliveryMode, ['onsite', 'remote'], true)) {
                throw new LogicException('Кандидат сессии не соответствует школьному преподаванию.');
            }
            $key = $candidate->classSubjectId.':'.($candidate->periodId ?? '');
            if (isset($desired[$key])) {
                throw new LogicException('Два кандидата претендуют на один слот сессии.');
            }
            $desired[$key] = true;
            $row = ClassSession::query()->where('date', $date)->where('class_subject_id', $candidate->classSubjectId)
                ->where('period_id', $candidate->periodId)->lockForUpdate()->first();
            if ($row !== null && $row->status !== 'planned') {
                $skipped++;

                continue;
            }
            $attributes = [
                'school_id' => $schoolId, 'date' => $date, 'class_subject_id' => $candidate->classSubjectId,
                'class_id' => $candidate->classId, 'group_id' => $candidate->groupId,
                'period_id' => $candidate->periodId, 'timetable_entry_id' => $candidate->timetableEntryId,
                'planned_teacher_id' => $candidate->plannedTeacherId, 'room_id' => $candidate->roomId,
                'status' => $candidate->status, 'delivery_mode' => $candidate->deliveryMode,
            ];
            if ($row === null) {
                ClassSession::query()->create(attributes: $attributes);
                $created++;
                $cancelled += (int) ($candidate->status === 'cancelled');

                continue;
            }
            $row->fill($attributes);
            if (! $row->isDirty()) {
                $skipped++;

                continue;
            }
            $row->save();
            $updated++;
            $cancelled += (int) ($candidate->status === 'cancelled');
        }
        // Календарь/перенос/удалённая запись сетки снимают лишь устаревший план.
        ClassSession::query()->where('date', $date)->where('status', 'planned')->orderBy('id')->lockForUpdate()
            ->chunkById(count: 200, callback: function ($rows) use ($desired, &$removed): void {
                foreach ($rows as $row) {
                    if (! isset($desired[$row->class_subject_id.':'.($row->period_id ?? '')])) {
                        $removed += $row->delete() ? 1 : 0;
                    }
                }
            });

        return new SessionWriteResult(created: $created, updated: $updated, cancelled: $cancelled, removed: $removed, skipped: $skipped);
    }
}
