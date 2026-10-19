<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Run;

use AiCore\Application\Run\RecordRunIntent;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class RunLeaseMigrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_unused_lease_schema_round_trips_without_losing_an_intent(): void
    {
        AiPolicy::forPlatform();
        $school = SchoolRef::create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $intent = app(RecordRunIntent::class)->execute($school, 'tutor', 'school:'.$school, 100);
            $migration = require dirname((new \ReflectionClass(AiRunIntent::class))->getFileName(), 4).'/database/migrations/2026_10_17_030000_add_run_lease_maintenance.php';
            $migration->down();
            self::assertFalse(Schema::hasColumn('ai_run_intents', 'lease_maintenance'));
            $migration->up();
            $saved = AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->sole();
            self::assertNull($saved->lease_maintenance);
            self::assertSame(AiRunIntent::PENDING, $saved->state);
        });
    }

    public function test_used_command_identity_budget_and_unknown_custody_survive_refused_rollback_even_after_terminal_settlement(): void
    {
        AiPolicy::forPlatform();
        $school = SchoolRef::create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $intent = app(RecordRunIntent::class)->execute($school, 'tutor', 'school:'.$school, 100);
            $migration = require dirname((new \ReflectionClass(AiRunIntent::class))->getFileName(), 4).'/database/migrations/2026_10_17_030000_add_run_lease_maintenance.php';
            foreach (['pending', 'unknown', 'confirmed', 'operator_needed'] as $outcome) {
                $state = ['operation_id' => (string) Str::uuid7(), 'outcome' => $outcome, 'attempts' => 1, 'recoveries' => 2];
                AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)
                    ->update(['lease_maintenance' => json_encode($state, JSON_THROW_ON_ERROR)]);
                try {
                    $migration->down();
                    self::fail('Used renewal custody was discarded.');
                } catch (QueryException $error) {
                    self::assertSame('23514', $error->errorInfo[0]);
                }
                self::assertEquals($state, AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->sole()->lease_maintenance);
                self::assertTrue(Schema::hasColumn('ai_run_intents', 'lease_maintenance'));
            }
            AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->update(['state' => AiRunIntent::REJECTED]);
            try {
                $migration->down();
                self::fail('Terminal state discarded a used renewal command.');
            } catch (QueryException $error) {
                self::assertSame('23514', $error->errorInfo[0]);
            }
            self::assertEquals($state, AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->sole()->lease_maintenance);
        });
    }
}
