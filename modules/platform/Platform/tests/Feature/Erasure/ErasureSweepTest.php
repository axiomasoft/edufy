<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Erasure;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Platform\Domain\Models\ErasureRequest;

final class ErasureSweepTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_sweep_visits_late_lower_ids_once_and_keeps_school_requests_out(): void
    {
        $tenant = app(TenantContext::class);
        $make = static fn (array $attributes = []) => ErasureRequest::factory()->create($attributes + [
            'subject_user_id' => (string) Str::uuid7(), 'requested_by' => (string) Str::uuid7(),
        ]);
        $school = (string) Str::uuid7();
        $schoolRequest = $tenant->runFor(new TenantKey('school', $school), fn () => $make(['school_id' => $school]));
        $visited = [];
        $lateId = '01910000-0000-7000-8000-000000000001';
        $tenant->runFor(TenantKey::platform(), function () use ($make, &$visited, $lateId): void {
            foreach (range(1, 50) as $number) {
                $make(['status' => ['received', 'in_progress', 'pending', 'blocked'][$number % 4]]);
            }
            ErasureRequest::saving(function (ErasureRequest $request) use ($make, &$visited, $lateId): void {
                if ($request->status->value !== 'in_progress') {
                    return;
                }
                $visited[] = $request->id;
                if (count($visited) === 50) {
                    $make(['id' => $lateId]);
                }
            });
        });
        $this->artisan('erasure:run', ['--limit' => 52])->assertSuccessful();
        self::assertCount(51, $visited);
        self::assertCount(51, array_unique($visited));
        self::assertSame($lateId, $visited[50]);
        self::assertSame('received', $tenant->runFor(new TenantKey('school', $school), fn () => $schoolRequest->fresh()->status->value));
    }
}
