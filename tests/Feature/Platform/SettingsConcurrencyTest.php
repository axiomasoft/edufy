<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Database\Seeders\SetDefinitionsSeeder;
use Government\Domain\Models\Country;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class SettingsConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SetScopeLevelsSeeder::class);
        SetScopeLevel::query()->where('key', 'school')->update(['is_active' => true]);
    }

    private function definition(?string $minimum = null): SetDefinition
    {
        return SetDefinition::factory()->create(['category' => 'platform', 'value_type' => 'int', 'default_value' => 200,
            'scope_levels' => ['school'], 'constraints' => ['min' => 1], 'value_schema' => ['type' => 'integer'], 'minimum_key' => $minimum]);
    }

    private function worker(string $key, string $level, string $id, int $value, ?int $revision = 0): array
    {
        $token = (string) Str::uuid7();
        $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/settings-worker.php', $key, $level, $id, (string) $value,
            $revision === null ? '-' : (string) $revision, $token], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 15);
        $this->assertSame("READY\n", fgets($pipes[1]));

        return [$process, $pipes, $token];
    }

    private function workerResult(array $worker): string
    {
        [$process, $pipes] = $worker;
        $result = trim(stream_get_contents($pipes[1]));
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);

        return $result;
    }

    private function assertWaiting(array $worker): void
    {
        $deadline = microtime(true) + 5;
        do {
            $row = DB::selectOne('SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', ['settings-worker-'.$worker[2]]);
            if ($row?->wait_event_type === 'Lock') {
                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        $this->fail('The real worker did not wait on the retained settings lock.');
    }

    public function test_concurrent_first_insert_with_same_revision_has_one_winner_and_one_audit(): void
    {
        $definition = $this->definition();
        $school = School::factory()->create();
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["settings-target:{$definition->key}:school:{$school->id}"]);
        $a = $this->worker(key: $definition->key, level: 'school', id: $school->id, value: 300);
        $b = $this->worker(key: $definition->key, level: 'school', id: $school->id, value: 400);
        $this->assertWaiting($a);
        $this->assertWaiting($b);
        DB::commit();
        $results = [$this->workerResult($a), $this->workerResult($b)];
        sort($results);
        $this->assertSame(['CONFLICT', 'OK'], $results);
        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: fn () => $this->assertSame(1, AuditLog::query()->where('action', 'settings.changed')->count()));
    }

    public function test_a_lock_on_one_school_does_not_serialize_another_school(): void
    {
        $definition = $this->definition();
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["settings-target:{$definition->key}:school:{$schoolA->id}"]);
        $worker = $this->worker(key: $definition->key, level: 'school', id: $schoolB->id, value: 300);
        $this->assertSame('OK', $this->workerResult($worker));
        DB::rollBack();
    }

    public function test_authoritative_read_keeps_floor_and_negative_override_locked_until_outer_commit(): void
    {
        $this->seed(SetDefinitionsSeeder::class);
        $country = Country::query()->create(['code' => 'AA', 'name' => 'Test country']);
        $school = School::factory()->create(['country_id' => $country->id]);
        $definition = $this->definition(minimum: 'privacy.att_retention_floor_days');
        DB::beginTransaction();
        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: fn () => app(SettingsPort::class)->explain(key: $definition->key, authoritative: true));
        $floor = $this->worker(key: 'privacy.att_retention_floor_days', level: 'country', id: $country->id, value: 250);
        $override = $this->worker(key: $definition->key, level: 'school', id: $school->id, value: 300);
        $this->assertWaiting($floor);
        $this->assertWaiting($override);
        DB::commit();
        $this->assertSame('OK', $this->workerResult($floor));
        $this->assertSame('OK', $this->workerResult($override));
    }
}
