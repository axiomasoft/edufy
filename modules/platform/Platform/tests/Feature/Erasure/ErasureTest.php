<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Erasure;

use Files\Contracts\Hold;
use Files\Contracts\ResolveDownload;
use Files\Domain\Models\File;
use Files\Infrastructure\Erasure\FileErasureHandler;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Government\Domain\Models\Country;
use Identity\Domain\Models\AuthSession;
use Identity\Domain\Models\PasswordResetToken;
use Identity\Domain\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Journal\Domain\Models\BehaviorNote;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Application\Erasure\DetectOverdueRequests;
use Platform\Application\Erasure\RunErasure;
use Platform\Application\Erasure\SubmitErasureRequest;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Platform\Contracts\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\ErasureRequest;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class ErasureTest extends TestCase
{
    use DatabaseMigrations;

    private TenantContext $tenant;

    private User $subject;

    private User $actor;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantContext::class);
        $this->subject = User::factory()->create(['phone' => '+79990000123', 'avatar_url' => 'private-photo', 'birth_date' => '2010-01-01']);
        $this->actor = User::factory()->create(['is_platform_admin' => true]);
        $country = Country::query()->create(['code' => 'EE', 'name' => 'Erasure country']);
        $this->school = School::factory()->create(['country_id' => $country->id]);
    }

    private function submit(): ErasureRequest
    {
        return app(SubmitErasureRequest::class)->execute(subjectUserId: $this->subject->id, requestedBy: $this->actor->id);
    }

    private function runRequest(ErasureRequest $request): ErasureRequest
    {
        return app(RunErasure::class)->execute(requestId: $request->id);
    }

    public function test_erasure_visits_every_contour_preserves_archive_audit_and_tombstones_subject_files_across_schools(): void
    {
        $otherSchool = School::factory()->create(['country_id' => $this->school->country_id]);
        $archive = $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => BehaviorNote::factory()->create(['school_id' => $this->school->id, 'student_id' => $this->subject->id, 'author_id' => $this->actor->id]));
        $archiveBefore = $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => $archive->refresh()->getAttributes());
        $files = [];
        foreach ([$this->school, $otherSchool] as $school) {
            $files[] = $this->tenant->runForSchool(schoolId: $school->id, operation: function () use ($school): File {
                $file = File::factory()->create(['school_id' => $school->id, 'uploaded_by' => $this->subject->id]);
                Storage::disk('testing')->put(path: $file->storage_key, contents: 'subject personal bytes');

                return $file;
            });
        }
        $unrelated = $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => File::factory()->create(['school_id' => $this->school->id, 'uploaded_by' => $this->actor->id]));
        Storage::disk('testing')->put(path: $unrelated->storage_key, contents: 'other bytes');
        $originalEmail = $this->subject->email;
        AuthSession::query()->insert(['id' => 'erasure-session', 'user_id' => $this->subject->id, 'ip_address' => '192.0.2.1', 'user_agent' => 'private-device', 'payload' => 'private session', 'last_activity' => time()]);
        PasswordResetToken::query()->insert(['email' => $originalEmail, 'token' => 'private-token']);
        $historical = $this->tenant->runPlatform(operation: fn () => app(AuditPort::class)->write(new AuditRecord(action: 'previous.subject.event', actorId: $this->subject->id)));
        $this->tenant->runPlatform(operation: function () use ($files, $historical): void {
            $request = $this->submit();
            $this->assertEqualsWithDelta(30 * 86400, $request->sla_due_at->timestamp - $request->requested_at->timestamp, 1);
            $result = $this->runRequest($request);
            $this->assertSame(ErasureStatus::Completed, $result->status);
            $this->assertSame(array_keys(app(DataLifecycleRegistry::class)->erasureHandlers()), array_keys($result->reports));
            foreach (['jrn_archive', 'bil_ledger', 'audit_log', 'idt_archive', 'sch_archive', 'org_archive'] as $contour) {
                $this->assertSame('retain', $result->reports[$contour]['action']);
                $this->assertNotEmpty($result->reports[$contour]['retention_basis']);
            }
            $this->assertNotNull(app(AuditPort::class)->find($historical));
            $this->assertSame(1, AuditLog::query()->where('action', 'privacy.erasure.requested')->count());
            $event = AuditLog::query()->where('action', 'privacy.erasure.completed')->firstOrFail();
            $this->assertEquals($result->reports, $event->payload['reports']);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->assertSame(1, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
            foreach ($files as $file) {
                $this->assertFalse(Storage::disk('testing')->exists($file->storage_key));
            }
        });
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => $this->assertSame($archiveBefore, $archive->refresh()->getAttributes()));
        $erased = $this->subject->refresh();
        $this->assertNotNull($erased->deleted_at);
        $this->assertSame('', $erased->name);
        $this->assertNull($erased->phone);
        $this->assertNull($erased->birth_date);
        $this->assertNull($erased->avatar_url);
        $this->assertSame('erased+'.$erased->id.'@invalid.example', $erased->email);
        $this->assertTrue(User::withTrashed()->whereKey($erased->id)->exists());
        $this->assertFalse(User::query()->whereKey($erased->id)->exists());
        $this->assertSame(0, AuthSession::query()->where('user_id', $erased->id)->count());
        $this->assertSame(0, PasswordResetToken::query()->where('email', $originalEmail)->count());
        foreach ($files as $file) {
            $this->tenant->runForSchool(schoolId: $file->school_id, operation: function () use ($file): void {
                $this->assertNotNull($file->refresh()->expires_at);
                $this->assertNotNull($file->bytes_purged_at);
                $this->assertNull(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: $this->subject->id));
            });
        }
        $this->assertTrue(Storage::disk('testing')->exists($unrelated->storage_key));
    }

    public function test_erasure_removes_preferences_and_anonymizes_full_notification_partition_keys_without_touching_others(): void
    {
        DB::statement("CREATE TABLE IF NOT EXISTS notifications_2026_08 PARTITION OF notifications FOR VALUES FROM ('2026-08-01') TO ('2026-09-01')");
        NotificationPreference::factory()->create(['user_id' => $this->subject->id]);
        NotificationPreference::factory()->create(['user_id' => $this->actor->id]);
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function (): void {
            $notification = Notification::factory()->create(['school_id' => $this->school->id, 'notifiable_id' => $this->subject->id, 'data' => ['name' => 'private subject'], 'created_at' => '2026-09-01 00:00:00+00']);
            Notification::factory()->create(['id' => $notification->id, 'school_id' => $this->school->id, 'notifiable_id' => $this->actor->id, 'data' => ['message' => 'untouched'], 'created_at' => '2026-08-01 00:00:00+00']);
            Notification::factory()->create(['school_id' => $this->school->id, 'notifiable_id' => $this->actor->id, 'data' => ['student_id' => $this->subject->id, 'name' => 'private about subject']]);
            Notification::factory()->count(200)->create(['school_id' => $this->school->id, 'notifiable_id' => $this->subject->id, 'data' => ['name' => 'many private notifications']]);
        });
        $this->tenant->runPlatform(operation: fn () => $this->runRequest($this->submit()));
        $this->assertSame(0, NotificationPreference::query()->where('user_id', $this->subject->id)->count());
        $this->assertSame(1, NotificationPreference::query()->where('user_id', $this->actor->id)->count());
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function (): void {
            $this->assertSame(202, Notification::query()->whereRaw(sql: 'data = ?::jsonb', bindings: ['{}'])->count());
            $this->assertSame(1, Notification::query()->whereRaw(sql: 'data = ?::jsonb', bindings: ['{"message":"untouched"}'])->count());
        });
    }

    public function test_missing_contour_report_leaves_request_in_progress_and_retry_completes_with_one_audit(): void
    {
        $registry = app(DataLifecycleRegistry::class);
        $registry->registerErasure(contour: 'failure_fixture', handler: ErasureMissingReport::class, models: []);
        $this->tenant->runPlatform(operation: function (): void {
            $request = $this->submit();
            try {
                $this->runRequest($request);
                $this->fail('Expected missing report');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('Missing erasure report', $exception->getMessage());
            }
            $this->assertSame(ErasureStatus::InProgress, $request->refresh()->status);
            $this->assertNull($request->completed_at);
            $this->assertSame(0, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
            app()->bind(ErasureMissingReport::class, ErasureRecoveredReport::class);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->assertSame(1, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
        });
    }

    public function test_overdue_detector_excludes_terminal_and_future_requests_and_respects_context(): void
    {
        $this->tenant->runPlatform(operation: function (): void {
            $request = $this->submit();
            $request->forceFill(['requested_at' => now()->subDays(40), 'sla_due_at' => now()->subDay()])->save();
            $this->assertSame([$request->id], app(DetectOverdueRequests::class)->execute());
            $this->runRequest($request);
            $this->assertSame([], app(DetectOverdueRequests::class)->execute());
        });
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function (): void {
            $request = $this->submit();
            $this->assertSame([], app(DetectOverdueRequests::class)->execute());
            $request->forceFill(['requested_at' => now()->subDays(40), 'sla_due_at' => now()->subDay()])->save();
            $this->assertSame([$request->id], app(DetectOverdueRequests::class)->execute());
        });
        $this->tenant->runPlatform(operation: fn () => $this->assertSame([], app(DetectOverdueRequests::class)->execute()));
    }

    public function test_two_real_connections_cannot_execute_the_same_subject_concurrently(): void
    {
        $this->tenant->runPlatform(operation: function (): void {
            $request = $this->submit();
            config(['database.connections.erasure_peer' => config('database.connections.pgsql')]);
            $peer = DB::connection('erasure_peer');
            $key = 'erasure:'.$this->subject->id;
            $peer->select(query: 'SELECT pg_advisory_lock(hashtextextended(?, 0))', bindings: [$key]);
            try {
                try {
                    $this->runRequest($request);
                    $this->fail('Expected subject lock rejection');
                } catch (\LogicException $exception) {
                    $this->assertStringContainsString('already running', $exception->getMessage());
                }
                $this->assertSame(ErasureStatus::Received, $request->refresh()->status);
            } finally {
                $peer->select(query: 'SELECT pg_advisory_unlock(hashtextextended(?, 0))', bindings: [$key]);
                DB::purge('erasure_peer');
            }
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
        });
    }

    public function test_failed_audit_never_closes_the_request_and_retry_restores_the_tail(): void
    {
        $this->tenant->runPlatform(operation: function (): void {
            $request = $this->submit();
            $audit = app(AuditPort::class);
            $failed = \Mockery::mock(AuditPort::class);
            $failed->shouldReceive('write')->once()->andThrow(new \RuntimeException('audit unavailable'));
            try {
                (new RunErasure(registry: app(DataLifecycleRegistry::class), audit: $failed))->execute(requestId: $request->id);
                $this->fail('Expected audit failure');
            } catch (\RuntimeException $exception) {
                $this->assertSame('audit unavailable', $exception->getMessage());
            }
            $this->assertSame(ErasureStatus::InProgress, $request->refresh()->status);
            $this->assertNull($request->completed_at);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->assertSame(1, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
        });
    }

    public function test_file_hold_is_reported_as_retained_and_erasure_does_not_destroy_held_bytes(): void
    {
        $file = $this->tenant->runForSchool(schoolId: $this->school->id, operation: function (): File {
            $file = File::factory()->create(['school_id' => $this->school->id, 'uploaded_by' => $this->subject->id]);
            Storage::disk('testing')->put(path: $file->storage_key, contents: 'held personal bytes');
            app(Hold::class)->hold(fileId: $file->id, until: now()->addDays(10), reason: 'investigation');

            return $file;
        });
        $this->tenant->runPlatform(operation: function () use ($file): void {
            $result = $this->runRequest($this->submit());
            $this->assertSame(1, $result->reports['att_files']['counts']['retained']);
            $this->assertNotEmpty($result->reports['att_files']['retention_basis']);
            $this->assertTrue(Storage::disk('testing')->exists($file->storage_key));
        });
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: fn () => $this->assertNull($file->refresh()->expires_at));
    }

    public function test_retry_skips_confirmed_file_tombstones_without_revisiting_the_provider(): void
    {
        $this->tenant->runForSchool(schoolId: $this->school->id, operation: function (): void {
            $file = File::factory()->create(['school_id' => $this->school->id, 'uploaded_by' => $this->subject->id]);
            Storage::disk('testing')->put(path: $file->storage_key, contents: 'subject bytes');
        });
        $this->tenant->runPlatform(operation: function (): void {
            $this->assertSame(1, app(FileErasureHandler::class)->erase(subjectUserId: $this->subject->id)->counts['tombstoned']);
            $provider = \Mockery::mock(Factory::class);
            $provider->shouldNotReceive('disk');
            $handler = new FileErasureHandler(registry: app(DataLifecycleRegistry::class), lock: app(FileRetentionLock::class), storage: $provider);
            $this->assertSame(1, $handler->erase(subjectUserId: $this->subject->id)->counts['tombstoned']);
        });
    }

    public function test_time_budget_exhaustion_leaves_a_nonterminal_retryable_request(): void
    {
        $this->tenant->runPlatform(operation: function (): void {
            $request = $this->submit();
            try {
                app(RunErasure::class)->execute(requestId: $request->id, deadline: microtime(true) - 1);
                $this->fail('Expected budget exhaustion');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('time budget exhausted', $exception->getMessage());
            }
            $this->assertSame(ErasureStatus::InProgress, $request->refresh()->status);
            $this->assertNull($request->completed_at);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
        });
    }

    public function test_erasure_scheduler_and_command_are_registered_and_bounded(): void
    {
        $this->tenant->runPlatform(operation: fn () => $this->submit());
        $this->artisan('erasure:run', ['--limit' => 1])->assertSuccessful();
        $this->artisan('erasure:run', ['--limit' => 0])->assertFailed();
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty(array_filter($events, fn ($event) => str_contains($event->command ?? '', 'erasure:run')));
        $this->tenant->runPlatform(operation: fn () => $this->assertSame(1, ErasureRequest::query()->where('status', 'completed')->count()));
    }
}

final readonly class ErasureMissingReport implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ?ErasureReport
    {
        return null;
    }
}
final readonly class ErasureRecoveredReport implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ?ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'Fixture hold');
    }
}
