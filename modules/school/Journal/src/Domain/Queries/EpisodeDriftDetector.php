<?php

declare(strict_types=1);

namespace Journal\Domain\Queries;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Attendance;

final readonly class EpisodeDriftDetector
{
    public function __construct(private TenantContext $tenant) {}

    /** @return list<string> */
    public function ids(?string $afterId = null, int $limit = 1000): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Размер пачки должен быть от 1 до 1000.');
        }
        $school = $this->tenant->key()->storedId() ?? throw new JournalException('Нужен контекст школы.');
        $base = Attendance::query()->where('jrn_attendance.source', 'episode');
        if ($afterId !== null) {
            $base->where('jrn_attendance.id', '>', $afterId);
        }
        $missing = (clone $base)->whereNotExists(function (Builder $query) use ($school): void {
            $query->select(DB::raw('1'))->from('jrn_absence_episodes as e')->where('e.school_id', $school)->whereColumn('e.id', 'jrn_attendance.absence_episode_id');
        });
        $joined = (clone $base)->join('jrn_absence_episodes as e', 'e.id', '=', 'jrn_attendance.absence_episode_id')->where('e.school_id', $school);
        $queries = [
            $missing,
            (clone $joined)->whereNotIn('e.status', ['declared', 'confirmed']),
            (clone $joined)->whereColumn('e.student_id', '!=', 'jrn_attendance.student_id'),
            (clone $joined)->whereColumn('jrn_attendance.date', '<', 'e.starts_on'),
            (clone $joined)->whereNotNull('e.ends_on')->whereColumn('jrn_attendance.date', '>', 'e.ends_on'),
        ];
        $ids = [];
        foreach ($queries as $query) {
            foreach ($query->orderBy('jrn_attendance.id')->limit($limit)->pluck('jrn_attendance.id')->all() as $id) {
                if (is_string($id)) {
                    $ids[] = $id;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return ModelSnapshot::stringList(array_slice($ids, 0, $limit));
    }
}
