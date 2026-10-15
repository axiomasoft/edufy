<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\School;

use Closure;
use Clubs\Application\Ports\School\ScheduleAudience;
use Clubs\Application\Ports\School\ScheduleCalendarDay;
use Clubs\Application\Ports\School\ScheduleSource;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/**
 * C3.1: schedule facts for club materialization come from school.schedule_source.*. The call scope is the current
 * tenant (school, or platform for the active-school sweep); an unanswered or malformed read fails closed.
 */
final readonly class HttpScheduleSource implements ScheduleSource
{
    private const string CAPABILITY = 'academy.school.schedule_source.read';

    /** @param Closure(string): CallContext $context purpose -> context in the current tenant scope */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function activeSchoolIds(?string $afterId = null, int $limit = 100): array
    {
        return $this->strings($this->read('active_school_ids', ['after_id' => $afterId, 'limit' => $limit]));
    }

    public function audiences(array $subjectIds): array
    {
        if ($subjectIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->list($this->read('audiences', ['subject_ids' => array_values(array_unique($subjectIds))])) as $row) {
            if (! is_array($row) || ! is_string($row['subject_id'] ?? null) || ! is_string($row['academic_year_id'] ?? null) || ! is_bool($row['active'] ?? null)) {
                throw $this->violation();
            }
            $out[$row['subject_id']] = new ScheduleAudience($row['subject_id'], self::str($row['class_id'] ?? null), self::str($row['group_id'] ?? null),
                self::str($row['teacher_id'] ?? null), $row['academic_year_id'], is_int($row['grade'] ?? null) ? $row['grade'] : null,
                $row['active'], self::str($row['calendar_class_id'] ?? null));
        }

        return $out;
    }

    public function calendar(string $date): array
    {
        $out = [];
        foreach ($this->list($this->read('calendar', ['date' => $date])) as $row) {
            if (! is_array($row) || ! is_string($row['type'] ?? null)) {
                throw $this->violation();
            }
            $out[] = new ScheduleCalendarDay($row['type'], is_int($row['weekday'] ?? null) ? $row['weekday'] : null,
                is_int($row['grade'] ?? null) ? $row['grade'] : null, self::str($row['class_id'] ?? null));
        }

        return $out;
    }

    public function assertRooms(array $roomIds): void
    {
        if ($roomIds !== []) {
            $this->call('assert_rooms', ['room_ids' => array_values(array_unique($roomIds))]);
        }
    }

    public function termStartsOn(ScheduleAudience $audience, string $date): string
    {
        $starts = $this->read('term_starts_on', ['audience' => [
            'subject_id' => $audience->subjectId, 'class_id' => $audience->classId, 'group_id' => $audience->groupId,
            'teacher_id' => $audience->teacherId, 'academic_year_id' => $audience->academicYearId, 'grade' => $audience->grade,
            'active' => $audience->active, 'calendar_class_id' => $audience->calendarClassId,
        ], 'date' => $date]);
        if (! is_string($starts)) {
            throw $this->violation();
        }

        return $starts;
    }

    /** @param array<string, mixed> $payload */
    private function read(string $operation, array $payload): mixed
    {
        $data = $this->call($operation, $payload);
        if (! array_key_exists('result', $data)) {
            throw $this->violation();
        }

        return $data['result'];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, array $payload): array
    {
        $result = $this->client->call('school.schedule_source.'.$operation, $payload, ($this->context)('schedule_source.'.$operation));
        if (! $result->ok() || ! is_array($result->data)) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $result->data;
    }

    /** @return list<mixed> */
    private function list(mixed $rows): array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw $this->violation();
        }

        return $rows;
    }

    /** @return list<string> */
    private function strings(mixed $ids): array
    {
        $ids = $this->list($ids);
        if (array_filter($ids, static fn (mixed $id): bool => ! is_string($id)) !== []) {
            throw $this->violation();
        }

        return $ids;
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function violation(): CapabilityUnavailable
    {
        return new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:contract_violation:unknown');
    }
}
