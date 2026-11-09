<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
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

final readonly class ClassTermTeachingEloquentReader implements ClassTermTeachingReader
{
    public function __construct(private TenantContext $tenant, private ClassTermContextReader $contexts, private AttendanceSessionReadAdmission $admission, private ClassTermTeachingProjection $projection) {}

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
                [$groups, $subjects] = $this->projection->collect($context, $rowLimit);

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

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
    }
}
