<?php

declare(strict_types=1);

namespace Journal\Application\Attendance;

use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Contracts\AbsenceDocument;
use Journal\Contracts\AbsenceInput;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\JournalException;
use Journal\Domain\Enums\AbsenceExcuseKind;
use Journal\Domain\Enums\AbsenceReason;
use Journal\Domain\Events\AbsenceMarked;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\ClassSession;
use Journal\Policies\JournalPolicy;

final readonly class MarkAttendanceAction implements AttendanceWriter
{
    public function __construct(private AttendanceService $service, private JournalPolicy $policy, private JournalEvents $events, private ApplyAbsenceEpisodeAction $applyEpisode, private RevertAbsenceEpisodeAction $revertEpisode, private AbsenceProofGate $proofs) {}

    public function mark(string $sessionId, array $marks, string $actorId): int
    {
        return DB::transaction(callback: function () use ($sessionId, $marks, $actorId): int {
            $session = ClassSession::query()->findOrFail($sessionId);
            $this->policy->write(actorId: $actorId, subjectId: $session->class_subject_id, plannedTeacherId: $session->planned_teacher_id);
            if ($session->status === 'cancelled') {
                throw new JournalException('Нельзя отметить отменённый урок.');
            }
            usort($marks, fn ($a, $b) => strcmp($a->studentId, $b->studentId));
            $roster = $this->service->roster(studentIds: array_map(fn ($mark) => $mark->studentId, $marks), session: $session);
            $seen = [];
            foreach ($marks as $mark) {
                $attributes = $this->service->attributes($mark);
                if (isset($seen[$mark->studentId]) || ! in_array($mark->studentId, $roster, true)) {
                    throw new JournalException('Ученик повторяется или не входит в состав урока на его дату.');
                }
                $seen[$mark->studentId] = true;
                $this->service->lock($mark->studentId);
                AttendanceEpisodeEffect::query()->where('student_id', $mark->studentId)->where('class_session_id', $sessionId)->where('overridden', false)->update(['overridden' => true]);
                AbsenceEpisode::query()->where('student_id', $mark->studentId)->whereIn('status', ['declared', 'confirmed'])->where('starts_on', '<=', $session->date->format('Y-m-d'))->chunkById(100, function ($episodes) use ($mark, $session, $actorId): void {
                    foreach ($episodes as $episode) {
                        if ($episode->ends_on !== null && $episode->ends_on->lt($session->date)) {
                            continue;
                        }
                        AttendanceEpisodeEffect::query()->firstOrCreate(attributes: ['episode_id' => $episode->id, 'class_session_id' => $session->id], values: ['school_id' => $session->school_id, 'student_id' => $mark->studentId, 'overridden' => true, 'applied_by' => $actorId]);
                    }
                });
                $row = Attendance::query()->updateOrCreate(attributes: ['class_session_id' => $sessionId, 'student_id' => $mark->studentId], values: [...$attributes, 'school_id' => $session->school_id, 'date' => $session->date, 'marked_by' => $actorId, 'absence_episode_id' => null, 'source' => 'manual']);
                if (in_array($mark->status, ['absent', 'excused'], true)) {
                    $this->events->publish(class: AbsenceMarked::class, payload: ['attendance_id' => $row->id, 'student_id' => $mark->studentId], actorId: $actorId);
                }
            }

            return count($marks);
        });
    }

    public function declare(AbsenceInput $input, string $actorId): string
    {
        return DB::transaction(callback: function () use ($input, $actorId): string {
            $this->service->authorize($actorId);
            if (AbsenceReason::tryFrom($input->reason) === null || ($input->excuseKind !== null && AbsenceExcuseKind::tryFrom($input->excuseKind) === null)) {
                throw new JournalException('Некорректная причина или вид документа.');
            }
            $this->service->lock($input->studentId);
            if (! AbsenceDocument::validDate($input->startsOn)
                || ($input->endsOn !== null && (! AbsenceDocument::validDate($input->endsOn) || $input->endsOn < $input->startsOn))
                || ! $this->service->enrolled(studentId: $input->studentId, date: $input->startsOn)) {
                throw new JournalException('Некорректный период или ученик не зачислен на его начало.');
            }
            $episode = AbsenceEpisode::query()->create(attributes: ['school_id' => $this->service->school(), 'student_id' => $input->studentId, 'starts_on' => $input->startsOn, 'ends_on' => $input->endsOn, 'reason' => $input->reason, 'excuse_kind' => $input->excuseKind, 'comment' => $input->document?->encode(), 'declared_by' => $actorId, 'status' => 'declared']);
            $this->proofs->link(episode: $episode, fileId: $input->documentFileId);
            $this->applyEpisode->execute(episodeId: $episode->id, actorId: $actorId);

            return $episode->id;
        });
    }

    public function apply(string $episodeId, string $actorId, bool $confirm = false): int
    {
        return $this->applyEpisode->execute(episodeId: $episodeId, actorId: $actorId, confirm: $confirm);
    }

    public function revert(string $episodeId, string $actorId, ?string $endsOn = null, string $status = 'cancelled'): int
    {
        return $this->revertEpisode->execute(episodeId: $episodeId, actorId: $actorId, endsOn: $endsOn, status: $status);
    }
}
