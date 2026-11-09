<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Reporting;

use Contingent\Application\Reporting\ClassRosterIntervalMapping;
use Contingent\Contracts\ClassRosterIntervals;
use Contingent\Contracts\ClassRosterIntervalsReader;
use Contingent\Contracts\RosterIntervalsUnavailable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;

final readonly class ClassRosterIntervalsEloquentReader implements ClassRosterIntervalsReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextReader $contexts,
        private AttendanceRosterReadAdmission $admission,
        private ClassRosterIntervalMapping $mapping,
    ) {}

    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassRosterIntervals
    {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded roster scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Roster snapshot requires its own PostgreSQL transaction.');
        }
        $context = $this->contexts->read($context->selection, $context->revision);
        $this->admission->assertCurrent($actorId, $context);
        $from = $context->facts['term']['starts_on'];
        $to = $context->facts['term']['ends_on'];
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= 366) {
            throw new InvalidArgumentException('Roster interval must be at most 366 local dates.');
        }
        try {
            [$classes, $schools, $observed] = $db->transaction(function () use ($db, $context, $from, $to, $rowLimit): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $observed = $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
                $classQuery = StudentEnrollment::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
                    ->where('enrolled_at', '<=', $to)->select(['id', 'school_id', 'student_id', 'class_id', 'enrolled_at', 'left_at', 'is_active', 'created_at', 'updated_at']);
                $primary = $this->overlapping((clone $classQuery)->where('class_id', $context->selection->classId), $from, $rowLimit);
                $students = array_values(array_unique(array_column($primary, 'student_id')));
                sort($students, SORT_STRING);
                $classes = [];
                $schools = [];
                foreach (array_chunk($students, 200) as $batch) {
                    // Other class episodes are ambiguity dependencies, never a second exported roster.
                    $classes = [...$classes, ...$this->overlapping((clone $classQuery)->whereIn('student_id', $batch), $from, $rowLimit - count($classes))];
                    $schoolQuery = SchoolEnrollment::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
                        ->whereIn('student_id', $batch)->where('enrolled_at', '<=', $to)
                        ->select(['id', 'school_id', 'student_id', 'enrolled_at', 'left_at', 'status', 'created_at', 'updated_at']);
                    $schools = [...$schools, ...$this->overlapping($schoolQuery, $from, $rowLimit - count($schools))];
                }

                return [$classes, $schools, $this->instant($observed)];
            });
        } catch (QueryException) {
            // QueryException includes SQL/bindings with student IDs. Do not disclose it or chain it to a report error.
            throw new RosterIntervalsUnavailable('roster_source_unavailable');
        }
        // Cross-module context checks and admission (possibly remote) stay outside our read transaction.
        $context = $this->contexts->read($context->selection, $context->revision);
        $this->admission->assertCurrent($actorId, $context);
        $result = $this->mapping->map($context, $classes, $schools, $observed, $this->instant('now'));
        if ($expectedRevision !== null && ! hash_equals($expectedRevision, $result->revision)) {
            throw new RosterIntervalsUnavailable('roster_changed');
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function overlapping(Builder $query, string $from, int $remaining): array
    {
        $rows = [];
        // Disjoint predicates preserve the existing tenant SQL guard; left_at is exclusive.
        foreach ([(clone $query)->whereNull('left_at'), (clone $query)->where('left_at', '>', $from)] as $branch) {
            foreach ($branch->orderBy('id')->limit($remaining - count($rows) + 1)->get() as $row) {
                $projection = $row->getAttributes();
                foreach ($projection as $key => $value) {
                    $projection[$key] = match (true) {
                        $value === null => null,
                        $key === 'is_active' => (bool) $value,
                        in_array($key, ['created_at', 'updated_at'], true) => $this->instant($value),
                        default => (string) $value,
                    };
                }
                $rows[] = $projection;
            }
            if (count($rows) > $remaining) {
                throw new RosterIntervalsUnavailable('roster_scan_limit');
            }
        }

        return $rows;
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
