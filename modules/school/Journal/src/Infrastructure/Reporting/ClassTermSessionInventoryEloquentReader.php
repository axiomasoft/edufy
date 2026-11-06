<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Journal\Application\Reporting\ClassTermSessionInventoryMapping;
use Journal\Domain\Models\ClassSession;
use LogicException;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSessionInventory;
use SchoolOrg\Contracts\ClassTermSessionInventoryReader;
use SchoolOrg\Contracts\ClassTermTeachingReader;
use SchoolOrg\Contracts\SessionInventoryUnavailable;

final readonly class ClassTermSessionInventoryEloquentReader implements ClassTermSessionInventoryReader
{
    public function __construct(private TenantContext $tenant, private ClassTermContextReader $contexts,
        private ClassTermTeachingReader $teachings, private AttendanceSessionReadAdmission $admission,
        private ClassTermSessionInventoryMapping $mapping) {}

    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassTermSessionInventory
    {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded inventory scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Session snapshot requires its own PostgreSQL transaction.');
        }
        $context = $this->contexts->read($context->selection, $context->revision);
        $this->admission->assertCurrent($actorId, $context);
        $teaching = $this->teachings->read($context, $actorId, rowLimit: $rowLimit);
        $from = $context->facts['term']['starts_on'];
        $to = $context->facts['term']['ends_on'];
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= 366) {
            throw new InvalidArgumentException('Inventory interval must be at most 366 local dates.');
        }
        try {
            [$rows, $observed] = $db->transaction(function () use ($db, $context, $teaching, $from, $to, $rowLimit): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $observed = $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
                $query = ClassSession::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
                    ->where('date', '>=', $from)->where('date', '<=', $to)
                    ->select(['id', 'school_id', 'class_id', 'group_id', 'class_subject_id', 'date', 'period_id', 'timetable_entry_id',
                        'status', 'delivery_mode', 'created_at', 'updated_at']);
                $rows = [];
                $this->collect((clone $query)->where('class_id', $context->selection->classId), $rows, $rowLimit);
                foreach (['group_id' => array_column($teaching->groups, 'id'), 'class_subject_id' => array_keys($teaching->audiences())] as $column => $ids) {
                    foreach (array_chunk($ids, 200) as $batch) {
                        $this->collect((clone $query)->whereIn($column, $batch), $rows, $rowLimit);
                    }
                }

                return [array_values($rows), $this->instant($observed)];
            });
        } catch (QueryException) {
            throw new SessionInventoryUnavailable('session_source_unavailable');
        }
        // Bracketed equality of independent owner snapshots, not one cross-owner atomic snapshot/fence.
        $this->teachings->read($context, $actorId, $teaching->revision, $rowLimit);
        $this->contexts->read($context->selection, $context->revision);
        $result = $this->mapping->map($teaching, $rows, $observed, $this->instant('now'));
        if ($expectedRevision !== null && ! hash_equals($expectedRevision, $result->revision)) {
            throw new SessionInventoryUnavailable('session_inventory_changed');
        }
        $this->admission->assertCurrent($actorId, $context);

        return $result;
    }

    /** Merge bounded audience branches by row UUID; overlaps are query overlap, not duplicated sessions. */
    private function collect(Builder $query, array &$rows, int $rowLimit): void
    {
        foreach ($query->orderBy('id')->limit($rowLimit + 1)->get() as $row) {
            $projection = $row->getAttributes();
            foreach ($projection as $key => $value) {
                $projection[$key] = $value === null ? null : (in_array($key, ['created_at', 'updated_at'], true) ? $this->instant($value) : (string) $value);
            }
            $rows[$row->id] = $projection;
            if (count($rows) > $rowLimit) {
                throw new SessionInventoryUnavailable('session_scan_limit');
            }
        }
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
    }
}
