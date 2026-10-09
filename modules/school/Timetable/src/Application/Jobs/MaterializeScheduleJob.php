<?php

declare(strict_types=1);

namespace Timetable\Application\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Edufy\Kernel\Tenancy\TenantContext;
use Timetable\Application\Materialization\MaterializeSchedule;

final class MaterializeScheduleJob implements ShouldQueue
{
    use Queueable;

    // Единственный владелец ретраев материализации — очередь; outbox ретраит только relay.
    public int $tries = 3;

    public int $timeout = 80;

    /** @var list<int> */
    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public string $schoolId, public ?string $from = null, public ?string $to = null) {}

    public function handle(MaterializeSchedule $materializer, TenantContext $tenant): void
    {
        try {
            $materializer->execute(schoolId: $this->schoolId, from: $this->from, to: $this->to);
        } finally {
            $tenant->clear();
        }
    }
}
