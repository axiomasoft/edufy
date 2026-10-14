<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\School;

use Closure;
use Clubs\Application\Ports\School\StudentLessonData;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Ports\School\StudentLessonReadResult;
use Clubs\Application\Ports\School\StudentLessonReadState;
use DateTimeImmutable;
use DateTimeInterface;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/**
 * C1.2: student lessons in an interval from the school (school.student_lesson_reader.for_interval). A student the school
 * did not answer for is unavailable (never "clear"); no answer at all fails closed with CapabilityUnavailable.
 */
final readonly class HttpStudentLessonReader implements StudentLessonReader
{
    /** @param Closure(string, string): CallContext $context school scope of the given school */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array
    {
        $ids = array_values(array_unique($studentIds));
        if ($ids === []) {
            return [];
        }
        $result = $this->client->call('school.student_lesson_reader.for_interval', ['school_id' => $schoolId, 'student_ids' => $ids,
            'starts_at' => $startsAt->format(DateTimeInterface::RFC3339), 'ends_at' => $endsAt->format(DateTimeInterface::RFC3339)],
            ($this->context)($schoolId, 'student_lesson_reader.for_interval'));
        $rows = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($rows)) {
            throw new CapabilityUnavailable('academy.school.student_lesson_reader.forInterval', 'school',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! in_array($row['student_id'] ?? null, $ids, true)) {
                continue;
            }
            $state = StudentLessonReadState::from((string) $row['state']);
            $lessons = $state !== StudentLessonReadState::Complete ? [] : array_map(fn (array $l): StudentLessonData => new StudentLessonData(
                (string) $l['class_subject_id'], $l['session_id'] ?? null, new DateTimeImmutable((string) $l['starts_at']), new DateTimeImmutable((string) $l['ends_at'])), (array) $row['lessons']);
            $out[(string) $row['student_id']] = new StudentLessonReadResult((string) $row['student_id'], $schoolId, $startsAt, $endsAt, $state, $lessons,
                $state === StudentLessonReadState::Complete ? null : (string) ($row['reason'] ?? 'unspecified'));
        }
        foreach ($ids as $id) {
            $out[$id] ??= new StudentLessonReadResult($id, $schoolId, $startsAt, $endsAt, StudentLessonReadState::Unavailable, [], 'not_answered');
        }

        return $out;
    }
}
