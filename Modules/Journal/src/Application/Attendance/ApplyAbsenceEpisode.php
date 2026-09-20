<?php

declare(strict_types=1);

namespace Journal\Application\Attendance;

use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Contracts\JournalException;
use Journal\Domain\Events\AbsenceEpisodeApplied;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\ClassSession;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ApplyAbsenceEpisode
{
    public function __construct(private AttendanceService $service, private JournalEvents $events) {}

    public function execute(string $episodeId, string $actorId, bool $confirm = false): int
    {
        return DB::transaction(callback: function () use ($episodeId, $actorId, $confirm): int {
            $this->service->authorize($actorId);
            $episode = AbsenceEpisode::query()->findOrFail($episodeId);
            $this->service->lock($episode->student_id);
            $episode->refresh();
            if (! in_array($episode->status->value, ['declared', 'confirmed'], true)) {
                throw new JournalException('Эпизод отменён или отклонён.');
            }
            $confirmed = $confirm && $episode->status->value !== 'confirmed';
            if ($confirmed) {
                $episode->update(['status' => 'confirmed', 'confirmed_by' => $actorId, 'confirmed_at' => now()]);
            }
            $changed = $this->service->restore($episode);
            $query = ClassSession::query()->whereBetween('date', [$episode->starts_on->format('Y-m-d'), $episode->ends_on?->format('Y-m-d') ?? $this->service->today()])->where('status', '!=', 'cancelled');
            $query->chunkById(200, function ($sessions) use ($episode, $actorId, &$changed): void {
                $subjects = [];
                $subjectData = $this->service->subjectData(
                    ModelSnapshot::stringList($sessions->pluck('class_subject_id')->all()),
                );
                $rows = Attendance::query()->where('student_id', $episode->student_id)->whereIn('class_session_id', $sessions->pluck('id')->all())->get()->keyBy('class_session_id');
                $episodeIds = array_values(array_unique([
                    $episode->id,
                    ...ModelSnapshot::stringList($rows->pluck('absence_episode_id')->filter()->all()),
                ]));
                $owners = AbsenceEpisode::query()->whereIn('id', $episodeIds)->get()->keyBy('id');
                $effects = AttendanceEpisodeEffect::query()->whereIn('episode_id', $episodeIds)->whereIn('class_session_id', $sessions->pluck('id')->all())->get()->keyBy(fn ($effect) => $effect->episode_id.':'.$effect->class_session_id);
                foreach ($sessions as $session) {
                    $date = $session->date->format('Y-m-d');
                    $subjects[$date] ??= $this->service->subjectsOn(studentId: $episode->student_id, date: $date);
                    $subject = $subjectData[$session->class_subject_id] ?? null;
                    if (! in_array($session->class_subject_id, $subjects[$date], true) || $subject === null || $subject->classId !== $session->class_id || $subject->groupId !== $session->group_id) {
                        continue;
                    }
                    $row = $rows[$session->id] ?? null;
                    $effect = $effects[$episode->id.':'.$session->id] ?? null;
                    if ($effect?->overridden || ($row !== null && $row->source === 'manual' && in_array($row->status->value, ['present', 'late', 'remote', 'excused'], true))) {
                        continue;
                    }
                    $previous = $row?->getAttributes();
                    if ($row !== null && $row->absence_episode_id !== null && $row->absence_episode_id !== $episode->id) {
                        $owner = $owners[$row->absence_episode_id] ?? null;
                        $oldEffect = $effects[$row->absence_episode_id.':'.$session->id] ?? null;
                        if ($owner === null || $oldEffect === null) {
                            throw new JournalException('Недостоверное происхождение строки посещаемости.');
                        }
                        if ($episode->status->value !== 'confirmed' || $owner->status->value !== 'declared') {
                            continue;
                        }
                        // Снимок содержит исходный manual/null, а не предыдущий эпизод:
                        // отмена нижнего слоя не может оживить его из вложенного снимка.
                        $previous = $oldEffect->previous;
                    }
                    $attributes = ['school_id' => $episode->school_id, 'class_session_id' => $session->id, 'student_id' => $episode->student_id, 'date' => $date, 'status' => $episode->status->value === 'confirmed' ? 'excused' : 'absent', 'excuse_type' => $episode->status->value === 'confirmed' ? (in_array($episode->reason->value, ['sick', 'family', 'school_event'], true) ? $episode->reason->value : 'other') : null, 'minutes_late' => null, 'comment' => null, 'marked_by' => null, 'absence_episode_id' => $episode->id, 'source' => 'episode'];
                    if ($effect === null) {
                        AttendanceEpisodeEffect::query()->create(attributes: ['school_id' => $episode->school_id, 'episode_id' => $episode->id, 'class_session_id' => $session->id, 'student_id' => $episode->student_id, 'previous' => $previous, 'applied_by' => $actorId]);
                    }
                    if ($row === null) {
                        Attendance::query()->create($attributes);
                        $changed++;
                    } else {
                        $row->fill($attributes);
                        if ($row->isDirty()) {
                            $row->save();
                            $changed++;
                        }
                    }
                }
            });
            if ($changed > 0 || $confirmed) {
                $this->events->publish(class: AbsenceEpisodeApplied::class, payload: ['episode_id' => $episode->id, 'student_id' => $episode->student_id, 'affected_count' => $changed], actorId: $actorId);
            }

            return $changed;
        });
    }
}
