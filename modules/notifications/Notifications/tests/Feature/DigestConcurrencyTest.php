<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Contingent\Domain\Models\SchoolStaff;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Contracts\NotificationCategory;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use SchoolOrg\Domain\Models\School;
use Symfony\Component\Process\Process;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;
use Tests\TestCase;

final class DigestConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_real_workers_serialize_one_window_and_commit_one_digest_and_channel_intent(): void
    {
        $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        SetScopeLevel::query()->where('key', 'user')->update(['is_active' => true]);
        $school = School::factory()->create();
        $user = User::factory()->create();
        $tenant = app(TenantContext::class);
        $settings = app(SettingsPort::class);
        $tenant->runFor(TenantKey::platform(), function () use ($settings): void {
            $settings->put(key: 'ntf.digest_send_jitter_minutes', level: 'platform', scopeId: null, value: 0);
            $settings->put(key: 'ntf.channel_allowlist', level: 'platform', scopeId: null, value: array_fill_keys(array_column(NotificationCategory::cases(), 'value'), ['inapp']));
        });
        $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $user, $settings): void {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $user->id]);
            $settings->put(key: 'ntf.digest_mode', level: 'user', scopeId: $user->id, value: 'daily_digest');
            Notification::query()->create(['type' => 'grades', 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => [],
                'category' => 'grades', 'school_id' => $school->id, 'created_at' => '2026-09-15 07:00:00+00', 'updated_at' => '2026-09-15 07:00:00+00']);
        });
        $barrier = storage_path('framework/testing/digest-race-'.str()->uuid7());
        file_put_contents($barrier.'.json', json_encode(['now' => '2026-09-15T08:00:00Z', 'barrier' => $barrier], JSON_THROW_ON_ERROR));
        $worker = base_path('modules/notifications/Notifications/tests/Feature/Fixtures/digest-worker.php');
        $first = new Process([PHP_BINARY, $worker, $barrier.'.json', 'first'], base_path(), timeout: 25);
        $second = new Process([PHP_BINARY, $worker, $barrier.'.json', 'second'], base_path(), timeout: 25);
        try {
            $first->start();
            $this->await(fn (): bool => is_file($barrier.'.ready'), $first);
            $second->start();
            $this->await(fn (): bool => DB::selectOne("SELECT count(*) AS count FROM pg_stat_activity WHERE application_name = 'edufy-digest-second' AND wait_event_type = 'Lock'")->count > 0, $second);
            touch($barrier.'.release');
            $first->wait();
            $second->wait();
            self::assertTrue($first->isSuccessful(), $first->getErrorOutput().$first->getOutput());
            self::assertTrue($second->isSuccessful(), $second->getErrorOutput().$second->getOutput());
            self::assertSame(1, json_decode($first->getOutput(), true, flags: JSON_THROW_ON_ERROR)['count']);
            self::assertSame(0, json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR)['count']);
            $tenant->runFor(new TenantKey('school', $school->id), function (): void {
                self::assertSame(1, Notification::query()->where('type', 'notifications.digest')->count());
                self::assertSame(1, NotificationDeliveryIntent::query()->count());
                self::assertTrue(Notification::query()->where('type', 'grades')->sole()->delivered_in_digest);
            });
        } finally {
            $first->stop();
            $second->stop();
            foreach (glob($barrier.'.*') as $file) {
                unlink($file);
            }
        }
    }

    private function await(callable $ready, Process $process): void
    {
        $until = microtime(true) + 10;
        while (! $ready()) {
            if (! $process->isRunning() || microtime(true) > $until) {
                self::fail('Digest barrier failed: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(20_000);
        }
    }
}
