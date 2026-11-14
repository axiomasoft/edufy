<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Platform\Application\Erasure\DetectOverdueRequests;
use Platform\Application\Erasure\RunErasure;
use Platform\Domain\Models\ErasureRequest;
use Platform\Infrastructure\Composition\OwnerAdmission;
use Platform\Infrastructure\Lifecycle\SchedulerLease;

final class RunErasureCommand extends Command
{
    protected $signature = 'erasure:run {--limit=50 : Maximum requests per invocation}';

    protected $description = 'Execute explicitly submitted erasure requests; report overdue requests.';

    public function handle(RunErasure|false|null $run = null, DetectOverdueRequests|false|null $overdue = null, SchedulerLease|false|null $lease = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('platform.console.runerasurecommand');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('Limit must be between 1 and 1000.');

            return self::FAILURE;
        }
        $lease = OwnerAdmission::resolve($lease, SchedulerLease::class);
        if (! $lease->tryAcquire('erasure-run')) {
            $this->line('blocked');

            return self::FAILURE;
        }
        try {
            $run = OwnerAdmission::resolve($run, RunErasure::class);
            $overdue = OwnerAdmission::resolve($overdue, DetectOverdueRequests::class);
            $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
            $remaining = $limit;
            $failed = false;
            $deadline = microtime(true) + 120;
            $tenant->runFor(TenantKey::platform(), function () use ($run, $overdue, &$remaining, &$failed, $deadline): void {
                foreach ($overdue->execute() as $id) {
                    $this->warn('Overdue erasure request: '.$id);
                }
                // lazyById pages with id > cursor. uuid v7 follows generate time, not commit time,
                // so a row that lands behind the cursor is skipped for the rest of the sweep (K-6).
                // Re-read open ids, excluding ones already visited. Status set and the attempt cap stay.
                $seen = [];
                while ($remaining > 0 && microtime(true) < $deadline) {
                    $query = ErasureRequest::query()
                        ->whereIn('status', ['received', 'in_progress', 'pending', 'blocked'])
                        ->orderBy('id')
                        ->limit(min(50, $remaining));
                    if ($seen !== []) {
                        $query->whereNotIn('id', $seen);
                    }
                    /** @var list<string> $ids */
                    $ids = $query->pluck('id')->all();
                    if ($ids === []) {
                        break;
                    }
                    foreach ($ids as $id) {
                        if ($remaining <= 0 || microtime(true) >= $deadline) {
                            break 2;
                        }
                        if (! is_string($id) || $id === '') {
                            $failed = true;
                            $this->error('Erasure request id is missing.');

                            break 2;
                        }
                        if (in_array($id, $seen, true)) {
                            $failed = true;
                            $this->error('Erasure request '.$id.' repeated after exclusion.');

                            break 2;
                        }
                        $seen[] = $id;
                        $remaining--;
                        try {
                            $run->execute(requestId: $id, deadline: $deadline);
                        } catch (\Throwable $exception) {
                            $this->error('Erasure request '.$id.' failed: '.$exception->getMessage());
                            $failed = true;
                        }
                    }
                }
            });

            return $failed ? self::FAILURE : self::SUCCESS;
        } finally {
            $lease->release('erasure-run');
        }
    }
}
