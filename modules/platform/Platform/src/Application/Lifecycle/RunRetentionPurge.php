<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Infrastructure\Lifecycle\CarrierReconciler;
use Platform\Infrastructure\Lifecycle\RetentionMetrics;
use Throwable;

final readonly class RunRetentionPurge
{
    public function __construct(
        private DataLifecycleRegistry $registry,
        private TenantContext $tenant,
        private RetentionMetrics $metrics,
        private CarrierReconciler $carriers,
    ) {}

    /** @return array<string,array{candidates:int,purged:int,skipped:array<string,int>}> */
    public function execute(?string $contour = null): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Retention runner must run outside a transaction.');
        }
        $this->carriers->assertReady();
        $policies = array_filter($this->registry->policies(), fn ($policy): bool => $contour === null || (new ($policy->model()))->getTable() === $contour);
        if ($policies === []) {
            throw new InvalidArgumentException('Unknown retention contour.');
        }
        $at = CarbonImmutable::now('UTC');
        $results = [];
        $failures = [];
        foreach ($policies as $policy) {
            $table = (new ($policy->model()))->getTable();
            try {
                /** @var RetentionResult $result */
                $result = $this->tenant->runFor(TenantKey::platform(), operation: fn () => $policy->purge(at: $at));
                $this->metrics->success(contour: $table, at: $at, result: $result);
                $results[$table] = $result->toArray();
            } catch (Throwable $exception) {
                $this->metrics->failure(contour: $table, exception: $exception::class);
                $failures[$table] = $exception;
            }
        }
        if ($failures !== []) {
            throw new LogicException('Retention contours failed: '.implode(', ', array_keys($failures)), previous: reset($failures));
        }

        return $results;
    }
}
