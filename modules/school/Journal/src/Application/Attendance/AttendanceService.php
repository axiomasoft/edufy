<?php

declare(strict_types=1);

namespace Journal\Application\Attendance;

use Carbon\CarbonImmutable;
use Contingent\Contracts\JournalStudentReader;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Journal\Application\Ports\Identity\SchoolMembershipReader;
use Journal\Contracts\AttendanceInput;
use Journal\Contracts\JournalException;
use Journal\Domain\Enums\AttendanceStatus;
use Journal\Domain\Enums\ExcuseType;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\ClassSession;
use SchoolOrg\Contracts\JournalSubjectData;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Contracts\SchoolReader;

final readonly class AttendanceService
{
    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships, private JournalStudentReader $students, private JournalSubjectReader $subjects, private SchoolReader $schools) {}

    public function school(): string
    {
        return $this->tenant->key()->storedId() ?? throw new JournalException('Нужен контекст школы.');
    }

    public function authorize(string $actorId): void
    {
        $facts = $this->memberships->inSchool(userId: $actorId, schoolId: $this->school());
        if (array_intersect($facts->positions, ['teacher', 'admin', 'director']) === []) {
            throw new JournalException('Эпизод доступен сотруднику текущей школы.');
        }
    }

    public function lock(string $studentId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$this->school().':attendance:'.$studentId]);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, JournalSubjectData>
     */
    public function subjectData(array $ids): array
    {
        return $this->subjects->subjects(ids: $ids);
    }

    public function enrolled(string $studentId, string $date): bool
    {
        return $this->students->enrolled(studentId: $studentId, date: $date);
    }

    public function today(): string
    {
        $school = $this->schools->get(schoolId: $this->school()) ?? throw new JournalException('Школа недоступна.');

        if ($school->timezone === '') {
            throw new JournalException('Не задан часовой пояс школы.');
        }

        return CarbonImmutable::now($school->timezone)->toDateString();
    }

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function roster(array $studentIds, ClassSession $session): array
    {
        $date = $session->date->format('Y-m-d');
        $subject = $this->subjects->subjects(ids: [$session->class_subject_id])[$session->class_subject_id] ?? null;
        if ($subject === null || $subject->classId !== $session->class_id || $subject->groupId !== $session->group_id) {
            return [];
        }
        $ids = $this->students->enrolledAmong(studentIds: $studentIds, date: $date, classId: $subject->classId);
        if ($subject->groupId !== null) {
            $ids = $this->subjects->groupMembersAmong(groupId: $subject->groupId, studentIds: $ids, date: $date);
        }

        return $ids;
    }

    public function eligible(string $studentId, ClassSession $session): bool
    {
        return in_array($studentId, $this->roster(studentIds: [$studentId], session: $session), true);
    }

    /** @return list<string> */
    public function subjectsOn(string $studentId, string $date): array
    {
        if (! $this->students->enrolled(studentId: $studentId, date: $date)) {
            return [];
        }
        $classes = $this->students->classIdsOverlapping(studentId: $studentId, startsOn: $date, endsOn: $date);

        return $this->subjects->activeTeachingIds(studentId: $studentId, classIds: $classes, startsOn: $date, endsOn: $date);
    }

    /** @return array<string, mixed> */
    public function attributes(AttendanceInput $input): array
    {
        if (AttendanceStatus::tryFrom($input->status) === null
            || ($input->status === 'late') !== ($input->minutesLate !== null)
            || ($input->minutesLate !== null && ($input->minutesLate < 0 || $input->minutesLate > 32767))
            || ($input->status === 'excused') !== ($input->excuseType !== null)
            || ($input->excuseType !== null && ExcuseType::tryFrom($input->excuseType) === null)
            || ($input->comment !== null && mb_strlen($input->comment) > 255)) {
            throw new JournalException('Некорректная отметка посещаемости.');
        }

        return ['status' => $input->status, 'minutes_late' => $input->minutesLate, 'excuse_type' => $input->excuseType, 'comment' => $input->comment];
    }

    public function restore(AbsenceEpisode $episode, bool $all = false): int
    {
        $query = Attendance::query()->where('absence_episode_id', $episode->id);
        $changed = 0;
        $today = $this->today();
        $query->orderBy('id')->chunkById(200, function ($rows) use ($episode, $all, $today, &$changed): void {
            $sessions = ClassSession::query()->whereIn('id', $rows->pluck('class_session_id')->all())->get()->keyBy('id');
            $effects = AttendanceEpisodeEffect::query()->where('episode_id', $episode->id)->whereIn('class_session_id', $rows->pluck('class_session_id')->all())->get()->keyBy('class_session_id');
            $subjects = [];
            $subjectData = $this->subjectData(
                ModelSnapshot::stringList($sessions->pluck('class_subject_id')->all()),
            );
            foreach ($rows as $row) {
                $date = $row->date->format('Y-m-d');
                $session = $sessions[$row->class_session_id] ?? throw new JournalException('Сессия недоступна.');
                $subject = $subjectData[$session->class_subject_id] ?? null;
                $subjects[$date] ??= $this->subjectsOn(studentId: $episode->student_id, date: $date);
                if (! $all && $date >= $episode->starts_on->format('Y-m-d')
                    && $date <= ($episode->ends_on?->format('Y-m-d') ?? $today)
                    && $session->status !== 'cancelled' && in_array($session->class_subject_id, $subjects[$date], true) && $subject !== null && $subject->classId === $session->class_id && $subject->groupId === $session->group_id) {
                    continue;
                }
                $effect = $effects[$row->class_session_id] ?? null;
                if ($effect === null || $effect->overridden) {
                    throw new JournalException('Не найден достоверный след для обратного применения.');
                }
                if ($effect->previous === null) {
                    $row->delete();
                } else {
                    $row->forceFill($effect->previous)->save();
                }
                $changed++;
            }
        });

        return $changed;
    }
}
