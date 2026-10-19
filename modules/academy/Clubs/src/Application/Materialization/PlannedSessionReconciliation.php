<?php

declare(strict_types=1);

namespace Clubs\Application\Materialization;

use Clubs\Domain\Models\ClubSession;
use DateTimeImmutable;

final class PlannedSessionReconciliation
{
    /** @param array<string, true> $expectedKeys map of "Y-m-d|H:i:s" */
    public function cancelStale(string $clubId, DateTimeImmutable $start, DateTimeImmutable $end, array $expectedKeys): int
    {
        $cancelled = 0;
        $from = $start->format('Y-m-d');
        $to = $end->format('Y-m-d');
        $sessions = ClubSession::query()
            ->where('club_id', $clubId)
            ->where('status', 'planned')
            ->whereNotNull('schedule_id')
            ->where('date', '>=', $from)
            ->where('date', '<=', $to)
            ->lockForUpdate()
            ->get();
        foreach ($sessions as $session) {
            $date = $session->getAttribute('date');
            $startsAt = $session->getAttribute('starts_at');
            if (! $date instanceof \DateTimeInterface || ! is_string($startsAt)) {
                continue;
            }
            $key = $date->format('Y-m-d').'|'.$startsAt;
            if (isset($expectedKeys[$key])) {
                continue;
            }
            $session->forceFill([
                'status' => 'cancelled',
                'notes' => 'Автоотмена: занятие отсутствует в актуальной сетке материализации.',
            ])->save();
            $cancelled++;
        }

        return $cancelled;
    }
}
