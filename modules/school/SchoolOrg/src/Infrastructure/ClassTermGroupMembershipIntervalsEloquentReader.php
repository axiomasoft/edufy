<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervalsReader;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;
use SchoolOrg\Domain\Models\ClassGroupMember;

final readonly class ClassTermGroupMembershipIntervalsEloquentReader implements ClassTermGroupMembershipIntervalsReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextReader $contexts,
        private AttendanceGroupMembershipReadAdmission $admission,
        private ClassTermTeachingProjection $projection,
    ) {}

    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, ?string $expectedTeachingRevision = null, int $rowLimit = 10000): ClassTermGroupMembershipIntervals
    {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded membership scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Membership snapshot requires its own PostgreSQL transaction.');
        }
        $context = $this->contexts->read($context->selection, $context->revision);
        $this->admission->assertCurrent($actorId, $context);
        $from = $context->facts['term']['starts_on'];
        $to = $context->facts['term']['ends_on'];
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= 366) {
            throw new InvalidArgumentException('Membership interval must be at most 366 local dates.');
        }
        try {
            [$teaching, $rows, $observed] = $db->transaction(function () use ($db, $context, $rowLimit, $from, $to): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $observed = $this->instant($db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at);
                [$groups, $subjects] = $this->projection->collect($context, $rowLimit);
                $teaching = new ClassTermTeachingSnapshot($context, $groups, $subjects, $observed, $this->instant('now'));
                $teaching->audiences();
                $rows = [];
                foreach (array_chunk(array_column($groups, 'id'), 200) as $batch) {
                    $base = ClassGroupMember::query()->useWritePdo()->where('school_id', $context->selection->schoolId)
                        ->whereIn('group_id', $batch)->where('joined_at', '<=', $to)
                        ->select(['id', 'school_id', 'group_id', 'student_id', 'joined_at', 'left_at', 'created_at', 'updated_at']);
                    // Disjoint branches preserve the tenant SQL guard. Term ends are inclusive, left_at exclusive.
                    foreach ([(clone $base)->whereNull('left_at'), (clone $base)->where('left_at', '>', $from)] as $query) {
                        foreach ($query->orderBy('id')->limit($rowLimit - count($rows) + 1)->get() as $row) {
                            $values = $row->getAttributes();
                            foreach ($values as $key => $value) {
                                $values[$key] = $value === null ? null : (in_array($key, ['created_at', 'updated_at'], true) ? $this->instant($value) : (string) $value);
                            }
                            $rows[] = $values;
                        }
                        if (count($rows) > $rowLimit) {
                            throw new GroupMembershipIntervalsUnavailable('membership_scan_limit');
                        }
                    }
                }

                return [$teaching, $rows, $observed];
            });
            // Admission can perform remote IO, so it and dependency checks stay outside SQL transactions.
            $context = $this->contexts->read($context->selection, $context->revision);
            $this->admission->assertCurrent($actorId, $context);
            $currentTeaching = $this->currentTeaching($db, $context, $rowLimit);
            if ($currentTeaching->revision !== $teaching->revision
                || ($expectedTeachingRevision !== null && ! hash_equals($expectedTeachingRevision, $teaching->revision))) {
                throw new GroupMembershipIntervalsUnavailable('membership_teaching_changed');
            }
            $context = $this->contexts->read($context->selection, $context->revision);
        } catch (QueryException) {
            // No original exception/SQL/bindings containing student IDs escapes the owner boundary.
            throw new GroupMembershipIntervalsUnavailable('membership_source_unavailable');
        }
        $result = new ClassTermGroupMembershipIntervals($teaching, $rows, $observed, $this->instant('now'));
        if ($expectedRevision !== null && ! hash_equals($expectedRevision, $result->revision)) {
            throw new GroupMembershipIntervalsUnavailable('membership_changed');
        }
        $this->admission->assertCurrent($actorId, $context);

        return $result;
    }

    private function currentTeaching(Connection $db, ClassTermContext $context, int $limit): ClassTermTeachingSnapshot
    {
        return $db->transaction(function () use ($db, $context, $limit): ClassTermTeachingSnapshot {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $observed = $this->instant($db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at);
            [$groups, $subjects] = $this->projection->collect($context, $limit);
            $snapshot = new ClassTermTeachingSnapshot($context, $groups, $subjects, $observed, $this->instant('now'));
            $snapshot->audiences();

            return $snapshot;
        });
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
