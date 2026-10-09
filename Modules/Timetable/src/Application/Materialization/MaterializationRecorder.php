<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Timetable\Contracts\SessionWriteResult;
use Timetable\Domain\Events\SessionsMaterialized;

final readonly class MaterializationRecorder
{
    public function __construct(private EventBus $events, private EventRegistry $registry, private TenantContext $tenant, private AuditPort $audit) {}

    public function recordDay(string $schoolId, string $date, SessionWriteResult $result): void
    {
        if ($result->changed()) {
            $this->events->publish(new SessionsMaterialized(tenant: $this->tenant, registry: $this->registry,
                payload: ['date' => $date, ...$result->counts()]));
        }
    }

    public function recordRun(string $schoolId, string $from, string $to, SessionWriteResult $result): void
    {
        $this->audit->write(new AuditRecord(action: 'timetable.materialization', schoolId: $schoolId,
            objectType: 'schedule', objectId: $schoolId, payload: ['from' => $from, 'to' => $to, ...$result->counts()]));
    }
}
