<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Timetable\Contracts\ClassSessionWriter;
use Timetable\Contracts\SessionWriteResult;

final readonly class MaterializeSchedule
{
    public function __construct(
        private TenantContext $tenant,
        private MaterializationWindow $window,
        private BuildSessionCandidates $candidates,
        private ClassSessionWriter $writer,
        private MaterializationRecorder $recorder,
    ) {}

    public function execute(string $schoolId, ?string $from = null, ?string $to = null): SessionWriteResult
    {
        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $from, $to): SessionWriteResult {
            $window = $this->window->resolve(schoolId: $schoolId, from: $from, to: $to);
            if ($window === null || $window['from']->gt($window['to'])) {
                return new SessionWriteResult;
            }
            $start = $window['from'];
            $end = $window['to'];
            $parityRule = $window['parity'];
            $counts = ['created' => 0, 'updated' => 0, 'cancelled' => 0, 'removed' => 0, 'skipped' => 0];
            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $date = $day->toDateString();
                $result = DB::transaction(function () use ($schoolId, $date, $parityRule): SessionWriteResult {
                    DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['timetable:'.$schoolId.':'.$date]);
                    $result = $this->writer->synchronize(schoolId: $schoolId, date: $date,
                        candidates: $this->candidates->forDate(date: $date, parityRule: $parityRule));
                    $this->recorder->recordDay(schoolId: $schoolId, date: $date, result: $result);

                    return $result;
                });
                foreach ($result->counts() as $key => $value) {
                    $counts[$key] += $value;
                }
            }
            $result = new SessionWriteResult(...$counts);
            $this->recorder->recordRun(schoolId: $schoolId, from: $start->toDateString(), to: $end->toDateString(), result: $result);

            return $result;
        });
    }
}
