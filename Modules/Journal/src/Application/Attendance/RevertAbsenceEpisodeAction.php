<?php

declare(strict_types=1);

namespace Journal\Application\Attendance;

use Illuminate\Support\Facades\DB;
use Journal\Application\Marks\JournalEvents;
use Journal\Contracts\AbsenceDocument;
use Journal\Contracts\JournalException;
use Journal\Domain\Events\AbsenceEpisodeReverted;
use Journal\Domain\Models\AbsenceEpisode;

final readonly class RevertAbsenceEpisodeAction
{
    public function __construct(private AttendanceService $service, private ApplyAbsenceEpisodeAction $apply, private JournalEvents $events) {}

    public function execute(string $episodeId, string $actorId, ?string $endsOn = null, string $status = 'cancelled'): int
    {
        return DB::transaction(callback: function () use ($episodeId, $actorId, $endsOn, $status): int {
            $this->service->authorize($actorId);
            $episode = AbsenceEpisode::query()->findOrFail($episodeId);
            $this->service->lock($episode->student_id);
            $episode->refresh();
            if ($endsOn !== null) {
                if (! in_array($episode->status->value, ['declared', 'confirmed'], true) || ! AbsenceDocument::validDate($endsOn) || $endsOn < $episode->starts_on->format('Y-m-d') || ($episode->ends_on !== null && $endsOn > $episode->ends_on->format('Y-m-d'))) {
                    throw new JournalException('Сокращение не может расширить или оживить эпизод.');
                }
                if ($episode->ends_on?->format('Y-m-d') === $endsOn) {
                    return 0;
                }
                $episode->update(['ends_on' => $endsOn]);
                $changed = $this->service->restore($episode);
            } else {
                if (! in_array($status, ['cancelled', 'rejected'], true)) {
                    throw new JournalException('Недопустимый исход отмены.');
                }
                if ($episode->status->value === $status) {
                    return 0;
                }
                $episode->update(['status' => $status, 'confirmed_by' => null, 'confirmed_at' => null]);
                $changed = $this->service->restore(episode: $episode, all: true);
            }
            // Первый применённый эпизод владеет строкой; после его отмены оставшиеся
            // документы применяются заново в стабильном порядке, без оживления отменённого.
            AbsenceEpisode::query()->where('student_id', $episode->student_id)->where('id', '!=', $episodeId)->whereIn('status', ['declared', 'confirmed'])->orderBy('id')->chunkById(100, function ($episodes) use ($actorId): void {
                foreach ($episodes as $other) {
                    $this->apply->execute(episodeId: $other->id, actorId: $actorId);
                }
            });
            $this->events->publish(class: AbsenceEpisodeReverted::class, payload: ['episode_id' => $episodeId, 'student_id' => $episode->student_id, 'affected_count' => $changed], actorId: $actorId);

            return $changed;
        });
    }
}
