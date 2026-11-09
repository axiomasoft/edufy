<?php

declare(strict_types=1);

namespace Platform\Tests\Feature;

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetScopeLevel;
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
        $process = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-d', 'implicit_flush=1', __DIR__.'/Fixtures/settings-worker.php', $key, $level, $id, (string) $value,
            $revision === null ? '-' : (string) $revision, $token], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $path = TestResourceGuard::storageRoot().'/policy-snapshot-worker-'.$token.'.txt';
        $deadline = microtime(true) + 20;
        do {
            if (is_file($path) && str_contains((string) file_get_contents($path), 'ready')) {
                return [$process, $pipes, $token];
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        $this->fail('settings worker did not start');
    }

    private function workerResult(array $worker): string
    {
        [$process, $pipes, $token] = $worker;
        $path = TestResourceGuard::storageRoot().'/policy-snapshot-worker-'.$token.'.txt';
        $deadline = microtime(true) + 20;
        $state = '';
        do {
            $state = is_file($path) ? (string) file_get_contents($path) : '';
            if (str_contains($state, 'result ')) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        proc_close($process);
        if (str_contains($state, 'result CONFLICT')) {
            return 'CONFLICT';
        }
        if (str_contains($state, 'result OK')) {
            return 'OK';
        }
        $this->fail($state);
    }

    private function assertWaiting(array $worker): void
    {
        $path = TestResourceGuard::storageRoot().'/policy-snapshot-worker-'.$worker[2].'.txt';
        $deadline = microtime(true) + 5;
        do {
            $state = is_file($path) ? (string) file_get_contents($path) : '';
            if (str_contains($state, 'before')) {
                usleep(200_000);
                $state = (string) file_get_contents($path);
                stream_set_blocking($worker[1][1], false);
                stream_set_blocking($worker[1][2], false);
                $this->assertStringNotContainsString('after', $state, stream_get_contents($worker[1][1])."\n".stream_get_contents($worker[1][2]));

                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        $this->fail('The settings worker did not reach the locked put. '.($state ?? ''));
    }

    public function test_concurrent_first_insert_with_same_revision_has_one_winner_and_one_audit(): void
    {
        $definition = $this->definition();
        $school = (string) Str::uuid();
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["settings-target:{$definition->key}:school:{$school}"]);
        $a = $this->worker(key: $definition->key, level: 'school', id: $school, value: 300);
        $this->assertWaiting($a);
        $b = $this->worker(key: $definition->key, level: 'school', id: $school, value: 400);
        $this->assertWaiting($b);
        DB::commit();
        $results = [$this->workerResult($a), $this->workerResult($b)];
        sort($results);
        $this->assertSame(['CONFLICT', 'OK'], $results);
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => $this->assertSame(1, AuditLog::query()->where('action', 'settings.changed')->count()));
    }

    public function test_a_lock_on_one_school_does_not_serialize_another_school(): void
    {
        $definition = $this->definition();
        $schoolA = (string) Str::uuid();
        $schoolB = (string) Str::uuid();
        DB::beginTransaction();
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["settings-target:{$definition->key}:school:{$schoolA}"]);
        $worker = $this->worker(key: $definition->key, level: 'school', id: $schoolB, value: 300);
        $this->assertSame('OK', $this->workerResult($worker));
        DB::rollBack();
    }

    public function test_authoritative_read_keeps_floor_and_negative_override_locked_until_outer_commit(): void
    {
        $this->seed(SetDefinitionsSeeder::class);
        $country = (string) Str::uuid();
        $school = (string) Str::uuid();
        app(SettingsPort::class)->registerScope('country', fn (): bool => true);
        app(SettingsPort::class)->registerParents('school', fn (string $id): array => ['country' => $country]);
        DB::table('set_scope_ancestry')->insert([
            'id' => (string) Str::uuid(),
            'child_level' => 'school',
            'child_id' => $school,
            'parent_level' => 'country',
            'parent_id' => $country,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $definition = $this->definition(minimum: 'privacy.att_retention_floor_days');
        DB::beginTransaction();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(SettingsPort::class)->explain(key: $definition->key, authoritative: true));
        $floor = $this->worker(key: 'privacy.att_retention_floor_days', level: 'country', id: $country, value: 250);
        $this->assertWaiting($floor);
        $override = $this->worker(key: $definition->key, level: 'school', id: $school, value: 300);
        $this->assertWaiting($override);
        DB::commit();
        $this->assertSame('OK', $this->workerResult($floor));
        $this->assertSame('OK', $this->workerResult($override));
    }
}
