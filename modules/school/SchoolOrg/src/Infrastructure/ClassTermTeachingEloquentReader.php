<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermTeachingReader;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;
use SchoolOrg\Contracts\SessionInventoryUnavailable;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;

final readonly class ClassTermTeachingEloquentReader implements ClassTermTeachingReader
{
    public function __construct(private TenantContext $tenant, private ClassTermContextReader $contexts, private AttendanceSessionReadAdmission $admission) {}

    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassTermTeachingSnapshot
    {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000) {
            throw new InvalidArgumentException('Bounded teaching scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Teaching snapshot requires its own PostgreSQL transaction.');
        }
        $context = $this->contexts->read($context->selection, $context->revision);
        $this->admission->assertCurrent($actorId, $context);
        try {
            [$groups, $subjects, $observed] = $db->transaction(function () use ($db, $context, $rowLimit): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $observed = $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
                $groupQuery = ClassGroup::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
                    ->select(['id', 'school_id', 'academic_year_id', 'class_id', 'kind', 'is_active', 'created_at', 'updated_at']);
                $groups = $this->rows((clone $groupQuery)->where('class_id', $context->selection->classId), $rowLimit);
                $streams = $this->rows((clone $groupQuery)->whereNull('class_id')->where('academic_year_id', $context->selection->academicYearId), $rowLimit);
                $groups = [...$groups, ...$streams];
                if (count($groups) > $rowLimit) {
                    throw new SessionInventoryUnavailable('teaching_scan_limit');
                }
                $subjectQuery = ClassSubject::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
                    ->select(['id', 'school_id', 'class_id', 'group_id', 'discipline_id', 'created_at', 'updated_at']);
                $subjects = $this->rows((clone $subjectQuery)->where('class_id', $context->selection->classId), $rowLimit);
                $subjects = array_column($subjects, null, 'id');
                foreach (array_chunk(array_column($groups, 'id'), 200) as $batch) {
                    foreach ($this->rows((clone $subjectQuery)->whereIn('group_id', $batch), $rowLimit) as $row) {
                        $subjects[$row['id']] = $row;
                    }
                    if (count($subjects) > $rowLimit) {
                        throw new SessionInventoryUnavailable('teaching_scan_limit');
                    }
                }
                $subjects = array_values($subjects);

                return [$groups, $subjects, $this->instant($observed)];
            });
        } catch (QueryException) {
            throw new SessionInventoryUnavailable('teaching_source_unavailable');
        }
        $context = $this->contexts->read($context->selection, $context->revision);
        $result = new ClassTermTeachingSnapshot($context, $groups, $subjects, $observed, $this->instant('now'));
        if ($observed > $result->fetchedAt) {
            throw new SessionInventoryUnavailable('source_clock_order');
        }
        $result->audiences();
        if ($expectedRevision !== null && ! hash_equals($expectedRevision, $result->revision)) {
            throw new SessionInventoryUnavailable('teaching_changed');
        }
        $this->admission->assertCurrent($actorId, $context);

        return $result;
    }

    private function rows(Builder $query, int $limit): array
    {
        $rows = [];
        foreach ($query->orderBy('id')->limit($limit + 1)->get() as $row) {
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
        if (count($rows) > $limit) {
            throw new SessionInventoryUnavailable('teaching_scan_limit');
        }

        return $rows;
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
    }
}
