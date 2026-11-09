<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Models\PrescreenVerdict;
use PHPUnit\Framework\Attributes\DataProvider;

/** DDL runs as the run-owned administrator, separately from runtime LOGIN behavior. */
final class PrescreenPreparationMigrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_unused_migration_round_trips_and_keeps_legacy_committed_verdicts(): void
    {
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000000_add_prescreen_preparation.php';
        $migration->down();
        self::assertFalse(Schema::hasColumn('mod_prescreen_verdicts', 'preparation'));
        $request = $this->input();
        app(TenantContext::class)->runFor(new TenantKey('school', $request['school_id']), function () use ($request, $migration): void {
            $legacy = PrescreenVerdict::query()->create(array_intersect_key($request, array_flip([
                'owner', 'object_type', 'object_id', 'object_revision', 'school_id', 'content_hash',
            ])) + ['policy_version' => 1, 'source' => 'snapshot', 'verdict' => 'allowed', 'status' => 'active', 'revision' => 1]);
            $migration->up();
            $gate = \Mockery::mock(PrescreenGate::class);
            $gate->shouldNotReceive('screen');
            $this->app->instance(PrescreenGate::class, $gate);
            $view = app(PrescreenDecisions::class)->request('community', $request);
            self::assertSame([$legacy->id, 'allowed', true], [$view['prescreen_id'], $view['verdict'], $view['current']]);
            self::assertSame('committed', $legacy->fresh()->preparation);
            $migration->down(); // No new owning intent: legacy custody can round-trip.
            self::assertSame('allowed', $legacy->fresh()->verdict);
            $migration->up();
        });
    }

    /** @return array<string, array{string}> */
    public static function usedPhases(): array
    {
        return ['dispatched' => ['started'], 'prepared' => ['prepared'], 'committed' => ['committed']];
    }

    #[DataProvider('usedPhases')]
    public function test_used_intent_custody_refuses_schema_rollback(string $phase): void
    {
        $request = $this->input();
        app(TenantContext::class)->runFor(new TenantKey('school', $request['school_id']), function () use ($request, $phase): void {
            PrescreenVerdict::query()->create(array_intersect_key($request, array_flip([
                'owner', 'object_type', 'object_id', 'object_revision', 'school_id', 'content_hash',
            ])) + ['policy_version' => 1, 'source' => 'snapshot', 'verdict' => 'held', 'status' => 'preparing',
                'revision' => 1, 'preparation' => $phase, 'request_binding' => str_repeat('a', 64)]);
        });
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_17_000000_add_prescreen_preparation.php';
        try {
            DB::transaction(fn () => $migration->down());
            self::fail('Used intent custody must prevent rollback.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->getCode());
        }
        self::assertTrue(Schema::hasColumn('mod_prescreen_verdicts', 'prepared_outcome'));
        app(TenantContext::class)->runFor(new TenantKey('school', $request['school_id']), function () use ($phase): void {
            self::assertSame($phase, PrescreenVerdict::query()->firstOrFail()->preparation);
        });
    }

    private function input(): array
    {
        return ['owner' => 'community', 'object_type' => 'post', 'object_id' => 'legacy', 'object_revision' => 1,
            'school_id' => (string) Str::uuid7(), 'content_hash' => hash('sha256', 'body'), 'snapshot' => ['body' => 'body'],
            'age_band' => 'teen', 'surface' => 'school_community', 'minor_surface' => true];
    }
}
