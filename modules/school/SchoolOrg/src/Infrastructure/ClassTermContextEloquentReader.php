<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Application\Reports\ClassTermContextMapping;
use SchoolOrg\Application\Reports\ContextSnapshotUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class ClassTermContextEloquentReader implements ClassTermContextReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextMapping $mapping,
        private ?TenantSqlTransaction $sqlTx = null,
    ) {}

    public function read(ClassTermSelection $selection, ?string $expectedRevision = null): ClassTermContext
    {
        $key = new TenantKey('school', $selection->schoolId);
        $this->tenant->assertKey($key);
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            // A nested/default read-committed or earlier snapshot cannot qualify a fresh read.
            throw new LogicException('Context snapshot requires its own PostgreSQL transaction.');
        }
        $context = $this->sqlTx()->run(
            callback: function (Connection $conn) use ($selection): ClassTermContext {
                $observation = $conn->selectOne('SELECT statement_timestamp() AS observed_at', [], false);
                $school = School::query()->useWritePdo()->whereKey($selection->schoolId)->first(['id', 'name', 'timezone', 'is_active', 'updated_at']);
                $class = SchoolClass::query()->useWritePdo()->where('school_id', $selection->schoolId)->whereKey($selection->classId)
                    ->first(['id', 'school_id', 'academic_year_id', 'name', 'grade', 'is_active', 'updated_at']);
                $year = AcademicYear::query()->useWritePdo()->where('school_id', $selection->schoolId)->whereKey($selection->academicYearId)
                    ->first(['id', 'school_id', 'name', 'starts_on', 'ends_on', 'is_current', 'updated_at']);
                $terms = AcademicTerm::query()->useWritePdo()->where('school_id', $selection->schoolId)->where('academic_year_id', $selection->academicYearId)
                    ->orderBy('id')->limit(1001)->get(['id', 'school_id', 'academic_year_id', 'term_type', 'number', 'name', 'grade_from', 'grade_to', 'starts_on', 'ends_on', 'updated_at']);
                if ($terms->count() > 1000) {
                    throw new ContextSnapshotUnavailable('context_scan_limit');
                }
                $term = $terms->firstWhere('id', $selection->termId);
                $days = $term === null ? collect() : CalendarDay::query()->useWritePdo()->where('school_id', $selection->schoolId)
                    ->whereBetween('date', [$term->getRawOriginal('starts_on'), $term->getRawOriginal('ends_on')])
                    ->orderBy('id')->limit(10001)->get(['id', 'school_id', 'academic_year_id', 'date', 'day_type', 'grade', 'class_id', 'moved_from_weekday', 'updated_at']);
                if ($days->count() > 10000) {
                    throw new ContextSnapshotUnavailable('context_scan_limit');
                }

                return $this->mapping->map($selection, $this->project($school), $this->project($class), $this->project($year),
                    $terms->map(fn (Model $row): array => $this->project($row))->all(),
                    $days->map(fn (Model $row): array => $this->project($row))->all(),
                    $this->instant($observation->observed_at), $this->instant('now'));
            },
            expected: $key,
            isolationSql: 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY',
        );
        if ($expectedRevision !== null && ! hash_equals($expectedRevision, $context->revision)) {
            throw new ContextSnapshotUnavailable('context_changed');
        }

        return $context;
    }

    /** @return array<string, mixed>|null */
    private function project(?Model $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $result = $row->getAttributes();
        foreach ($result as $key => $value) {
            $result[$key] = match (true) {
                $value === null => null,
                in_array($key, ['is_active', 'is_current'], true) => (bool) $value,
                in_array($key, ['grade', 'grade_from', 'grade_to', 'number', 'moved_from_weekday'], true) => (int) $value,
                $key === 'updated_at' => $this->instant($value),
                default => (string) $value,
            };
        }

        return $result;
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function sqlTx(): TenantSqlTransaction
    {
        return $this->sqlTx ?? app(TenantSqlTransaction::class);
    }
}
