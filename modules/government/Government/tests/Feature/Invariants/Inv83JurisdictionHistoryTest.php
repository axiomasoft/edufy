<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Invariants;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * INV-83 (C2.1): Government current/history/outbox are atomic locally; the school projection is eventual and never
 * an authorization source, so Government writes nothing outside its schema.
 */
final class Inv83JurisdictionHistoryTest extends ServiceTestCase
{
    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_transfer_closes_and_opens_history_with_a_revisioned_event_in_one_commit(): void
    {
        [$school, $actor, $a, $b] = $this->world();
        $this->change($school, $a, $actor, '2026-01-01');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->change($school, $b, $actor, '2026-06-01');
        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $q): bool => (bool) preg_match('/^\s*(update|insert|delete)/i', $q));
        DB::disableQueryLog();

        $rows = $this->tenant($school, fn () => SchoolMinistryHistory::query()->where('school_id', $school)->orderBy('valid_from')->get(['ministry_id', 'valid_to'])->toArray());
        $this->assertSame([[$a, '2026-06-01'], [$b, null]], array_map(fn (array $r): array => [$r['ministry_id'], $r['valid_to'] === null ? null : substr((string) $r['valid_to'], 0, 10)], $rows));
        $events = array_map(fn (string $p): array => json_decode($p, true, flags: JSON_THROW_ON_ERROR),
            DB::table('carrier_outbox')->where('name', 'gov.school.jurisdiction_changed')->pluck('payload')->all());
        $pick = fn (array $e): array => array_intersect_key($e['payload'] ?? $e, array_flip(['school_id', 'ministry_id', 'revision', 'valid_from']));
        $byRevision = array_column(array_map($pick, $events), null, 'revision');
        ksort($byRevision);
        $this->assertSame([1 => ['school_id' => $school, 'ministry_id' => $a, 'revision' => 1, 'valid_from' => '2026-01-01'],
            2 => ['school_id' => $school, 'ministry_id' => $b, 'revision' => 2, 'valid_from' => '2026-06-01']],
            array_map(fn (array $e): array => ['school_id' => $e['school_id'], 'ministry_id' => $e['ministry_id'], 'revision' => $e['revision'], 'valid_from' => $e['valid_from']], $byRevision));
        foreach ($writes as $sql) {
            $this->assertDoesNotMatchRegularExpression('/org_schools/i', $sql, 'Government must not write the school projection');
        }
    }

    public function test_a_failed_publish_rolls_back_history(): void
    {
        [$school, $actor, $a] = $this->world();
        try {
            DB::transaction(function () use ($school, $a, $actor): void {
                $this->change($school, $a, $actor, '2026-01-01');
                $this->assertSame(1, DB::table('carrier_outbox')->where('name', 'gov.school.jurisdiction_changed')->count());
                throw new RuntimeException('after commit point');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(0, $this->tenant($school, fn () => SchoolMinistryHistory::query()->where('school_id', $school)->count()));
        $this->assertSame(0, DB::table('carrier_outbox')->where('name', 'gov.school.jurisdiction_changed')->count());
    }

    /** @return array{string, string, string, string} */
    private function world(): array
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $accounts = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);

        return [(string) Str::uuid7(), $accounts[0], Ministry::factory()->create()->id, Ministry::factory()->create()->id];
    }

    private function change(string $school, string $ministry, string $actor, string $from): void
    {
        $this->tenant($school, fn () => app(ChangeSchoolJurisdiction::class)->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: $from));
    }

    private function tenant(string $school, Closure $run): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), $run);
    }
}
