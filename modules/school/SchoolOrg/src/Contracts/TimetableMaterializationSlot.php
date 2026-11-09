<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use DateTimeImmutable;

/**
 * Expected materialized schedule slot for a class/subgroup/stream teaching on an exact date (I02 M5).
 */
final readonly class TimetableMaterializationSlot
{
    public function __construct(
        public string $date,
        public string $classSubjectId,
        public ?string $classId,
        public ?string $groupId,
        public ?string $periodId,
        public ?string $timetableEntryId,
        public ?string $plannedTeacherId,
        public ?string $roomId,
        public string $status,
        public string $deliveryMode,
        public string $applicability,
        public ?string $sourceDate = null,
    ) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $this->date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $this->date) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_slot_date_invalid');
        }
        if ($this->sourceDate !== null) {
            $source = DateTimeImmutable::createFromFormat('!Y-m-d', $this->sourceDate);
            if ($source === false || $source->format('Y-m-d') !== $this->sourceDate) {
                throw new AttendanceMaterializationClosureUnavailable('materialization_slot_source_date_invalid');
            }
        }
        if (($this->classId === null) === ($this->groupId === null)
            || ! in_array($this->status, ['planned', 'cancelled'], true)
            || ! in_array($this->deliveryMode, ['onsite', 'remote'], true)
            || ! in_array($this->applicability, ['class', 'class_group', 'unresolved_cross_class_group'], true)) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_slot_invalid');
        }
    }

    public function slotKey(): string
    {
        return $this->classSubjectId.':'.$this->date.':'.($this->periodId ?? '');
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'applicability' => $this->applicability,
            'class_id' => $this->classId,
            'class_subject_id' => $this->classSubjectId,
            'date' => $this->date,
            'delivery_mode' => $this->deliveryMode,
            'group_id' => $this->groupId,
            'period_id' => $this->periodId,
            'planned_teacher_id' => $this->plannedTeacherId,
            'room_id' => $this->roomId,
            'source_date' => $this->sourceDate,
            'status' => $this->status,
            'timetable_entry_id' => $this->timetableEntryId,
        ];
    }
}
