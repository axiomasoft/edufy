<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Retention;

use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Files\Contracts\Hold;
use Files\Domain\Models\File;
use Government\Domain\Models\Country;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Lifecycle\BridgeEventRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\ChannelMetaRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\HeldMessageRetentionPolicy;
use Notifications\Domain\Models\Notification;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Platform\Contracts\RetentionDays;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\RetentionPartitionStep;
use Platform\Infrastructure\Outbox\DeadLetterStore;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class RetentionTest extends TestCase
{
    use DatabaseMigrations;

    private TenantContext $tenant;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantContext::class);
        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
        $country = Country::query()->create(['code' => 'AA', 'name' => 'Retention country']);
        $this->school = School::factory()->create(['country_id' => $country->id]);
    }

    private function file(int $age = 800): File
    {
        return $this->tenant->runForSchool(schoolId: $this->school->id, operation: function () use ($age): File {
            $file = File::factory()->create(['school_id' => $this->school->id, 'created_at' => now()->subDays($age)]);
            Storage::disk('testing')->put(path: $file->storage_key, contents: 'physical bytes');

            return $file;
        });
    }

    private function runFiles(): array
    {
        return app(RunRetentionPurge::class)->execute(contour: 'att_files')['att_files'];
    }

    private function refresh(File $file): File
    {
        return $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => $file->refresh());
    }

    public function test_outbox_retention_preserves_unacknowledged_dead_letter_payload_until_explicit_acknowledgement(): void
    {
        $payload = ['entity_id' => (string) Str::uuid7(), 'reason' => 'created'];
        $row = $this->tenant->runPlatform(operation: fn () => DomainEventOutbox::factory()->create([
            'status' => 'dead', 'created_at' => now()->subYears(5), 'payload' => $payload,
        ]));

        $this->assertThrows(
            fn () => app(RunRetentionPurge::class)->execute(contour: 'domain_event_outbox'),
            \InvalidArgumentException::class,
            'Unknown retention contour.',
        );
        $this->tenant->runPlatform(operation: function () use ($row, $payload): void {
            $row->refresh();
            self::assertSame('dead', $row->status);
            self::assertNull($row->getAttribute('acknowledged_at'));
            self::assertEquals($payload, $row->payload);
            self::assertTrue(app(DeadLetterStore::class)->acknowledge(eventId: $row->id));
            self::assertNotNull($row->fresh()->getAttribute('acknowledged_at'));
        });
        // Acknowledgement releases the safety floor; INV121 does not require an
        // unregistered contour to be purged or impose a cleanup deadline.
        $this->assertThrows(
            fn () => app(RunRetentionPurge::class)->execute(contour: 'domain_event_outbox'),
            \InvalidArgumentException::class,
            'Unknown retention contour.',
        );
    }

    public function test_retention_deletes_provider_bytes_keeps_tombstone_and_is_idempotent(): void
    {
        $old = $this->file();
        $young = $this->file(age: 10);
        $this->assertSame(['candidates' => 1, 'purged' => 1, 'skipped' => []], $this->runFiles());
        $this->assertFalse(Storage::disk('testing')->exists($old->storage_key));
        $this->assertTrue(Storage::disk('testing')->exists($young->storage_key));
        $this->assertNotNull($this->refresh($old)->expires_at);
        $this->assertNotNull($old->bytes_purged_at);
        $this->assertSame(0, $this->runFiles()['purged']);
        $this->assertNotNull(Cache::get('retention:last-success:att_files')['last_success_at']);
    }

    public function test_retention_skips_active_and_recent_complaint_and_permanent_archive_or_legal_hold(): void
    {
        $investigation = $this->file();
        $archive = $this->file(age: 3000);
        $legal = $this->file(age: 3000);
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function () use ($investigation, $archive, $legal): void {
            app(Hold::class)->hold(fileId: $investigation->id, until: now()->addDays(90), reason: 'investigation');
            app(Hold::class)->hold(fileId: $archive->id, until: now()->addDay(), reason: 'academic_archive');
            app(Hold::class)->hold(fileId: $legal->id, until: now()->addDay(), reason: 'legal_hold');
        });
        $this->travel(2)->days();
        $result = $this->runFiles();
        $this->assertSame(3, $result['candidates']);
        $this->assertSame(0, $result['purged']);
        $this->assertSame(['investigation' => 1, 'academic_archive' => 1, 'legal_hold' => 1], array_replace(['investigation' => 0, 'academic_archive' => 0, 'legal_hold' => 0], $result['skipped']));
        foreach ([$investigation, $archive, $legal] as $file) {
            $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
        }
    }

    public function test_retention_honors_country_floor_and_rejects_zero(): void
    {
        $file = $this->file();
        $this->tenant->runPlatform(operation: function (): void {
            app(SettingsPort::class)->put(key: 'privacy.att_retention_floor_days', level: 'country', scopeId: $this->school->country_id, value: 900);
            foreach (['privacy.att_retention_days', 'privacy.msg_retention_days', 'privacy.msg_metadata_retention_days', 'privacy.soc_retention_days', 'privacy.crisis_event_retention_years', 'ntf.retention_days'] as $key) {
                try {
                    app(SettingsPort::class)->put(key: $key, level: 'platform', scopeId: null, value: 0);
                    $this->fail("Zero accepted: {$key}");
                } catch (ValidationException) {
                    $this->addToAssertionCount(1);
                }
            }
        });
        $this->assertSame(0, $this->runFiles()['purged']);
        $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
    }

    public function test_message_metadata_has_a_separate_1095_day_floor_and_preserves_recent_delivery_facts(): void
    {
        $this->tenant->runPlatform(function (): void {
            app(SettingsPort::class)->put(key: 'privacy.msg_retention_days', level: 'platform', scopeId: null, value: 180);
            $this->assertSame(180, app(RetentionDays::class)->days('privacy.msg_retention_days'));
            $this->assertSame(1095, app(RetentionDays::class)->days('privacy.msg_metadata_retention_days'));
            $this->assertSame('privacy.msg_retention_days', app(HeldMessageRetentionPolicy::class)->settingKey());
            $this->assertSame('privacy.msg_metadata_retention_days', app(BridgeEventRetentionPolicy::class)->settingKey());
            try {
                app(SettingsPort::class)->put(key: 'privacy.msg_metadata_retention_days', level: 'platform', scopeId: null, value: 1094);
                $this->fail('Metadata floor was weakened.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
            $event = BridgeEvent::factory()->create(['event_id' => (string) Str::ulid(), 'chatom_message_ref' => 'delivery-ref', 'created_at' => now()->subDays(200)]);
            $result = app(BridgeEventRetentionPolicy::class)->purge(CarbonImmutable::now());
            $this->assertSame(0, $result->purged);
            $this->assertSame('delivery-ref', $event->refresh()->chatom_message_ref);
            $this->travel(900)->days();
            $result = app(BridgeEventRetentionPolicy::class)->purge(CarbonImmutable::now());
            $this->assertSame(1, $result->purged);
            $this->assertNull($event->refresh()->chatom_message_ref);
            $this->assertSame('delivered', $event->status->value);
        });
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function (): void {
            $actor = User::factory()->create();
            $meta = ChannelMeta::factory()->create(['school_id' => $this->school->id, 'kind' => 'direct', 'provisioned_by' => $actor->id, 'created_at' => now()->subDays(200)]);
            $this->assertSame(0, app(ChannelMetaRetentionPolicy::class)->purge(CarbonImmutable::now())->purged);
            $this->assertSame($actor->id, $meta->refresh()->provisioned_by);
        });
    }

    public function test_retention_is_only_writer_of_expiry_for_instance_builder_and_raw_updates(): void
    {
        $file = $this->file();
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function () use ($file): void {
            foreach ([fn () => $file->forceFill(['expires_at' => now()])->save(), fn () => File::query()->whereKey($file->id)->update(['expires_at' => now()]), fn () => DB::table('att_files')->where('id', $file->id)->update(['expires_at' => now()])] as $write) {
                try {
                    $write();
                    $this->fail('Unowned expiry write succeeded');
                } catch (LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
        });
        $this->assertNull($this->refresh($file)->expires_at);
    }

    private function partition(string $parent, string $name, string $start, string $end): void
    {
        DB::statement("CREATE TABLE {$name} PARTITION OF {$parent} FOR VALUES FROM ('{$start}') TO ('{$end}')");
    }

    public function test_retention_detaches_and_drops_old_notification_partition_keeps_neighbor_and_default(): void
    {
        $this->partition(parent: 'notifications', name: 'notifications_retention_old', start: '2020-01-01', end: '2020-02-01');
        $this->partition(parent: 'notifications', name: 'notifications_retention_neighbor', start: '2026-01-01', end: '2026-02-01');
        DB::statement('CREATE TABLE notifications_retention_default PARTITION OF notifications DEFAULT');
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => Notification::query()->insert(['id' => (string) Str::uuid7(), 'type' => 'notice', 'notifiable_type' => 'users', 'notifiable_id' => User::factory()->create()->id, 'data' => '{}', 'category' => 'crisis', 'school_id' => $this->school->id, 'created_at' => '2020-01-10', 'updated_at' => '2020-01-10']));
        $result = app(RunRetentionPurge::class)->execute(contour: 'notifications')['notifications'];
        $this->assertSame(1, $result['purged']);
        $this->assertNull(DB::selectOne("SELECT to_regclass('notifications_retention_old') AS relation")->relation);
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('notifications_retention_neighbor') AS relation")->relation);
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('notifications_retention_default') AS relation")->relation);
        $this->assertSame('dropped', RetentionPartitionStep::query()->where('partition_name', 'notifications_retention_old')->value('status'));
    }

    public function test_retention_audit_requires_three_calendar_years_after_account_deletion(): void
    {
        $this->partition(parent: 'audit_log', name: 'audit_retention_old', start: '2020-01-01', end: '2020-02-01');
        $user = User::factory()->create();
        $this->tenant->runPlatform(operation: fn () => app(AuditPort::class)->write(new AuditRecord(action: 'test', actorId: $user->id, createdAt: CarbonImmutable::parse('2020-01-10')->toDateTimeImmutable())));
        $run = fn () => app(RunRetentionPurge::class)->execute(contour: 'audit_log')['audit_log'];
        $this->assertSame(0, $run()['purged']);
        $user->forceFill(['deleted_at' => now()->subYears(2)])->save();
        $this->assertSame(0, $run()['purged']);
        $user->forceFill(['deleted_at' => now()->subYears(3)->subDay()])->save();
        $this->assertSame(1, $run()['purged']);
    }

    private function worker(string $operation, string $target, string $value = '-'): array
    {
        $token = (string) Str::uuid7();
        $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/retention-worker.php', $operation, $target, $value, $token], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 10);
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

    public function test_retention_concurrent_complaint_claim_preserves_bytes_and_retry_reads_committed_hold(): void
    {
        $file = $this->file();
        DB::beginTransaction();
        try {
            $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => app(Hold::class)->hold(fileId: $file->id, until: now()->addDays(90), reason: 'investigation'));
            $worker = $this->worker(operation: 'purge', target: 'att_files');
            $result = json_decode($this->workerResult($worker), true, flags: JSON_THROW_ON_ERROR)['att_files'];
            $this->assertSame(0, $result['purged']);
            $this->assertSame(1, $result['skipped']['busy']);
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $this->assertSame(['investigation' => 1], $this->runFiles()['skipped']);
        $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
        $this->assertNull($this->refresh($file)->expires_at);
    }

    public function test_retention_provider_lease_blocks_ancestry_move_without_a_long_transaction(): void
    {
        $country = Country::query()->create(['code' => 'BB', 'name' => 'New country']);
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function () use ($country): void {
            app(RetentionDays::class)->during(key: 'privacy.att_retention_days', operation: function (int $days) use ($country): void {
                $this->assertSame(0, DB::transactionLevel());
                $this->assertSame(730, $days);
                $worker = $this->worker(operation: 'move', target: $this->school->id, value: $country->id);
                $deadline = microtime(true) + 2;
                do {
                    $waiting = DB::selectOne(query: 'SELECT wait_event_type FROM pg_stat_activity WHERE application_name = ?', bindings: ['retention-worker-'.$worker[2]])?->wait_event_type;
                    if ($waiting === 'Lock') {
                        break;
                    }
                    usleep(20_000);
                } while (microtime(true) < $deadline);
                $this->assertSame('Lock', $waiting);
                $this->assertStringStartsWith('ERROR:', $this->workerResult($worker));
            });
        });
        $this->assertSame($this->school->country_id, $this->school->refresh()->country_id);
        DB::transaction(callback: fn () => School::query()->whereKey($this->school->id)->update(['country_id' => $country->id]));
        $this->assertSame($country->id, $this->school->refresh()->country_id);
    }

    public function test_retention_recovery_reattaches_detached_partition_when_policy_is_tightened(): void
    {
        $this->partition(parent: 'notifications', name: 'notifications_retention_recovery', start: '2024-01-01', end: '2024-02-01');
        $oid = DB::selectOne("SELECT to_regclass('notifications_retention_recovery')::oid AS oid")->oid;
        RetentionPartitionStep::query()->create(['parent_table' => 'notifications', 'partition_name' => 'notifications_retention_recovery', 'relation_oid' => $oid, 'lower_bound' => '2024-01-01', 'upper_bound' => '2024-02-01', 'status' => 'detaching']);
        DB::statement('ALTER TABLE notifications DETACH PARTITION notifications_retention_recovery CONCURRENTLY');
        $this->tenant->runPlatform(operation: fn () => app(SettingsPort::class)->put(key: 'ntf.retention_days', level: 'platform', scopeId: null, value: 3000));
        $this->assertSame(0, app(RunRetentionPurge::class)->execute(contour: 'notifications')['notifications']['purged']);
        $this->assertSame('attached', RetentionPartitionStep::query()->where('partition_name', 'notifications_retention_recovery')->value('status'));
        $this->assertTrue(DB::selectOne("SELECT EXISTS(SELECT 1 FROM pg_inherits WHERE inhparent = 'notifications'::regclass AND inhrelid = 'notifications_retention_recovery'::regclass) AS attached")->attached);
    }

    public function test_retention_finalizes_real_pending_detach_after_timeout_and_concurrent_purge_skips_it(): void
    {
        $this->partition(parent: 'notifications', name: 'notifications_retention_pending', start: '2020-01-01', end: '2020-02-01');
        DB::beginTransaction();
        try {
            $this->tenant->runPlatform(operation: fn () => Notification::query()->count());
            $worker = $this->worker(operation: 'purge', target: 'notifications');
            $deadline = microtime(true) + 2;
            do {
                $pending = DB::selectOne("SELECT inhdetachpending FROM pg_inherits WHERE inhrelid = 'notifications_retention_pending'::regclass")?->inhdetachpending;
                if ($pending) {
                    break;
                }
                usleep(20_000);
            } while (microtime(true) < $deadline);
            $this->assertTrue($pending);
            $other = $this->worker(operation: 'purge', target: 'notifications');
            $otherResult = json_decode($this->workerResult($other), true, flags: JSON_THROW_ON_ERROR)['notifications'];
            $this->assertSame(0, $otherResult['purged']);
            $this->assertSame(1, $otherResult['skipped']['busy']);
            $this->assertStringStartsWith('ERROR:', $this->workerResult($worker));
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $this->assertSame(1, app(RunRetentionPurge::class)->execute(contour: 'notifications')['notifications']['purged']);
        $this->assertNull(DB::selectOne("SELECT to_regclass('notifications_retention_pending') AS relation")->relation);
    }

    public function test_retention_provider_failure_preserves_retry_marker_and_does_not_report_success(): void
    {
        $file = $this->file();
        $factory = app(Factory::class);
        $failingDisk = \Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('exists')->andReturn(true);
        $failingDisk->shouldReceive('delete')->once()->andReturn(false);
        $failingFactory = \Mockery::mock(Factory::class);
        $failingFactory->shouldReceive('disk')->with('testing')->andReturn($failingDisk);
        app()->instance(Factory::class, $failingFactory);
        try {
            try {
                $this->runFiles();
                $this->fail('Failed deletion reported success');
            } catch (LogicException $error) {
                $this->assertStringContainsString('att_files', $error->getMessage());
            }
            $this->assertNotNull($this->refresh($file)->expires_at);
            $this->assertNull($file->bytes_purged_at);
            $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
            $this->assertNull(Cache::get('retention:last-success:att_files'));
        } finally {
            app()->instance(Factory::class, $factory);
        }
        $this->assertSame(1, $this->runFiles()['purged']);
        $this->assertFalse(Storage::disk('testing')->exists($file->storage_key));
    }

    public function test_retention_migrations_rollback_and_apply_preserve_files_and_neighbors(): void
    {
        $file = $this->file(age: 10);
        $filesMigration = require base_path('modules/files/Files/database/migrations/2026_09_14_052010_add_file_purge_acknowledgement.php');
        $stepsMigration = require base_path('modules/platform/Platform/database/migrations/2026_09_14_052000_create_retention_partition_steps.php');
        DB::transaction(callback: fn () => $filesMigration->down());
        DB::transaction(callback: fn () => $stepsMigration->down());
        DB::transaction(callback: fn () => $stepsMigration->up());
        DB::transaction(callback: fn () => $filesMigration->up());
        $this->assertSame($file->id, $this->refresh($file)->id);
        $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
        $this->assertNull(DB::selectOne("SELECT 1 FROM pg_partitioned_table WHERE partrelid = 'att_files'::regclass"));
    }

    public function test_retention_ancestry_guard_rejects_bulk_suffix_qualified_and_aliased_updates(): void
    {
        foreach (['UPDATE org_regions SET country_id = ? WHERE country_id = ?', 'UPDATE public.org_schools SET country_id = ? WHERE id = ?', 'UPDATE org_schools AS s SET country_id = ? WHERE s.id = ?', 'UPDATE org_schools SET country_id = ? WHERE id = ? OR id = ?'] as $sql) {
            try {
                DB::transaction(callback: fn () => DB::statement($sql, [$this->school->country_id, $this->school->id, $this->school->id]));
                $this->fail('Unsafe ancestry SQL was allowed');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
