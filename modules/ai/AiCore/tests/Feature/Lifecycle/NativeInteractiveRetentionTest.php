<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Lifecycle;

use AiCore\Application\Lifecycle\InteractiveErasureHandler;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Compliance\Enums\AdequacyStatus;
use AiCore\Domain\Compliance\Enums\RknVerdict;
use AiCore\Domain\Compliance\Models\AiCrossBorderNotification;
use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\VlmTriggerType;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use AiCore\Infrastructure\Lifecycle\AiSessionRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiVlmResultRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\CrisisRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\CrossBorderEvidenceRetentionPolicy;
use AiCore\Infrastructure\Settings\PolicySnapshotSettings;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Compliance/support.php';

/** AI-local successors only; actual Platform scheduling/authority remains pending in the frozen original. */
final class NativeInteractiveRetentionTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const array LOCAL_CAPABILITIES = [
        'ai.infrastructure.lifecycle.aisessionretentionpolicy.purge',
        'ai.infrastructure.lifecycle.aivlmresultretentionpolicy.purge',
        'ai.application.lifecycle.interactiveerasurehandler.erase',
    ];

    private string $originalBase;

    private array $schools;

    private array $visited = [];

    private string $student = '01920000-0000-7000-8000-0000000000b1';

    private string $otherStudent = '01920000-0000-7000-8000-0000000000b2';

    private string $author = '01920000-0000-7000-8000-0000000000b3';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        AiPolicy::forPlatform();
        $this->schools = [SchoolRef::create()->id, SchoolRef::create()->id];
        $this->seed(AiAgentsSeeder::class);
        app(EnsureTaskPartitions::class)->execute();
        OwnerRuntimeFixture::connect();
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertSame(0, DB::transactionLevel());

        // Use the installed local snapshot/override API; only upstream policy answers are fixture facts.
        self::assertInstanceOf(PolicySnapshotSettings::class, app(SettingsPort::class));
        // Explicit traversal answers, not school discovery or a purge scheduler.
        $registry = \Mockery::mock(DataLifecycleRegistry::class);
        $registry->shouldReceive('forEachContext')->andReturnUsing(function (callable $operation): void {
            foreach ([null, ...$this->schools] as $school) {
                $this->scope($school, function () use ($school, $operation): void {
                    $this->visited[] = $school;
                    $operation();
                });
            }
        });
        app()->instance(DataLifecycleRegistry::class, $registry);
        $this->originalBase = base_path();
        app()->setBasePath($this->localCatalog());
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        app(TenantContext::class)->clear();
        app()->setBasePath($this->originalBase);
        parent::tearDown();
    }

    public function test_production_retention_and_erasure_still_deny_before_mutation(): void
    {
        [$session, $vlm] = $this->rows($this->schools[0], $this->student, CarbonImmutable::now()->subDays(40));
        $before = [$session->getRawOriginal(), $vlm->getRawOriginal()];
        app()->setBasePath($this->originalBase);
        foreach (self::LOCAL_CAPABILITIES as $index => $capability) {
            self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities'][$capability]['available']);
            try {
                match ($index) {
                    0 => app(AiSessionRetentionPolicy::class)->purge(CarbonImmutable::now()),
                    1 => app(AiVlmResultRetentionPolicy::class)->purge(CarbonImmutable::now()),
                    2 => app(InteractiveErasureHandler::class)->erase($this->student),
                };
                self::fail('Component catalog enabled production retention/erasure.');
            } catch (CapabilityUnavailable $exception) {
                self::assertStringContainsString($capability, $exception->getMessage());
            }
        }
        $this->scope($this->schools[0], fn () => self::assertSame($before, [$session->refresh()->getRawOriginal(), $vlm->refresh()->getRawOriginal()]));
        self::assertSame([], $this->visited);
    }

    public function test_zero_floor_visits_named_contexts_and_deletes_nothing(): void
    {
        [$session, $vlm] = $this->rows($this->schools[0], $this->student, CarbonImmutable::now()->subDays(40));
        [$platform, $platformVlm] = $this->rows(null, $this->student, CarbonImmutable::now()->subDays(40));
        $sessions = $this->scope($this->schools[1], function () {
            $result = $this->policy(AiSession::class)->purge(CarbonImmutable::now());
            app(TenantContext::class)->assertKey(new TenantKey('school', $this->schools[1]));

            return $result;
        });
        $vlms = $this->scope(null, fn () => $this->policy(AiVlmResult::class)->purge(CarbonImmutable::now()));

        self::assertSame(0, $sessions->purged);
        self::assertGreaterThan(0, $sessions->candidates);
        self::assertSame(2, $sessions->candidates);
        self::assertSame(['platform_retention_floor' => 2], $sessions->skipped);
        self::assertSame(0, $vlms->purged);
        self::assertSame(2, $vlms->candidates);
        self::assertSame(['platform_retention_floor' => 1], $vlms->skipped);
        self::assertSame([null, ...$this->schools], $this->visited);
        $this->scope($this->schools[0], function () use ($session, $vlm): void {
            self::assertTrue(AiSession::query()->whereKey($session->id)->exists());
            self::assertTrue(AiVlmResult::query()->whereKey($vlm->id)->exists());
            self::assertSame('0.8100', $session->refresh()->attention_avg);
            self::assertSame('private transcript', $vlm->refresh()->recognized_text);
        });
        $this->scope(null, function () use ($platform, $platformVlm): void {
            self::assertTrue(AiSession::query()->whereKey($platform->id)->exists());
            self::assertTrue(AiVlmResult::query()->whereKey($platformVlm->id)->exists());
        });
    }

    public function test_retention_deletes_only_expired_session_and_vlm_rows(): void
    {
        [$old, $expired] = $this->rows($this->schools[0], $this->student, CarbonImmutable::now()->subDays(40));
        [$fresh, $freshVlm] = $this->rows($this->schools[0], $this->student, CarbonImmutable::now(), AiSessionStatus::Active);
        [$boundary, $boundaryVlm] = $this->rows($this->schools[1], $this->student, CarbonImmutable::now()->subDays(30));
        [$vlms, $sessions] = $this->scope(null, function (): array {
            foreach (['privacy.ai_session_retention_days', 'privacy.ai_vlm_result_retention_days'] as $key) {
                app(SettingsPort::class)->put(key: $key, level: 'platform', scopeId: null, value: 30);
                self::assertSame(30, app(SettingsPort::class)->resolve($key));
            }

            // Execute each real owner policy directly: no replacement for RunRetentionPurge is introduced.
            return [$this->policy(AiVlmResult::class)->purge(CarbonImmutable::now()), $this->policy(AiSession::class)->purge(CarbonImmutable::now())];
        });

        self::assertSame(1, $sessions->purged);
        self::assertSame(1, $vlms->purged);
        self::assertSame(1, $sessions->candidates);
        self::assertSame(1, $vlms->candidates);
        $this->scope($this->schools[0], function () use ($old, $fresh, $expired, $freshVlm): void {
            self::assertFalse(AiSession::query()->whereKey($old->id)->exists());
            self::assertFalse(AiVlmResult::query()->whereKey($expired->id)->exists());
            self::assertTrue(AiSession::query()->whereKey($fresh->id)->exists());
            self::assertTrue(AiVlmResult::query()->whereKey($freshVlm->id)->exists());
            self::assertSame(AiSessionStatus::Active, $fresh->refresh()->status);
        });
        $this->scope($this->schools[1], function () use ($boundary, $boundaryVlm): void {
            self::assertTrue(AiSession::query()->whereKey($boundary->id)->exists());
            self::assertTrue(AiVlmResult::query()->whereKey($boundaryVlm->id)->exists());
        });
    }

    public function test_cross_border_evidence_and_crisis_declarations_retain_their_basis(): void
    {
        $this->scope(null, function (): void {
            $recipient = crossBorderRecipient(UserRef::create(['id' => $this->author]), AdequacyStatus::Unknown)->refresh();
            crossBorderNotification(UserRef::create(['id' => $this->author]), $recipient, new DateTimeImmutable('2026-09-01'), RknVerdict::Pending);
            $crisis = AiCrisisEvent::factory()->create(['student_id' => $this->student])->refresh();
            $before = [$recipient->getRawOriginal(), AiCrossBorderNotification::query()->sole()->getRawOriginal(), $crisis->getRawOriginal()];
            $recipientPolicy = $this->policy(AiCrossBorderRecipient::class);
            $notificationPolicy = $this->policy(AiCrossBorderNotification::class);
            $recipients = $recipientPolicy->purge(CarbonImmutable::now()->addYears(10));
            $notifications = $notificationPolicy->purge(CarbonImmutable::now()->addYears(10));

            self::assertSame('retain', $recipientPolicy->mechanism());
            self::assertContains(CrossBorderEvidenceRetentionPolicy::BASIS, $recipientPolicy->guards());
            self::assertSame('retain', $notificationPolicy->mechanism());
            self::assertContains(CrossBorderEvidenceRetentionPolicy::BASIS, $notificationPolicy->guards());
            self::assertInstanceOf(CrisisRetentionPolicy::class, $this->policy(AiCrisisEvent::class));
            self::assertSame('privacy.crisis_event_retention_years', $this->policy(AiCrisisEvent::class)->settingKey());
            self::assertContains('crisis_retention_floor', $this->policy(AiCrisisEvent::class)->guards());
            self::assertInstanceOf(AiSessionRetentionPolicy::class, $this->policy(AiSession::class));
            self::assertInstanceOf(AiVlmResultRetentionPolicy::class, $this->policy(AiVlmResult::class));
            self::assertSame(0, $recipients->purged);
            self::assertSame(0, $notifications->purged);
            self::assertSame(1, $recipients->candidates);
            self::assertSame(1, $notifications->candidates);
            self::assertSame(['cross_border_evidence_retain' => 1], $recipients->skipped);
            self::assertSame(['cross_border_evidence_retain' => 1], $notifications->skipped);
            self::assertTrue(AiCrossBorderRecipient::query()->whereKey($recipient->id)->exists());
            self::assertSame(1, AiCrossBorderNotification::query()->count());
            self::assertSame($before, [$recipient->refresh()->getRawOriginal(), AiCrossBorderNotification::query()->sole()->getRawOriginal(), $crisis->refresh()->getRawOriginal()]);
        });
    }

    public function test_erasure_clears_subject_derivatives_and_keeps_native_task_spend_custody(): void
    {
        $task = $this->scope($this->schools[0], fn () => AiTask::factory()->create([
            'agent_id' => AiAgent::query()->where('code', 'homework_check')->sole()->id,
            'school_id' => $this->schools[0], 'student_id' => $this->student, 'initiated_by' => $this->author,
            // Opaque Commerce references; no balance, reserve, capture or money delivery is claimed.
            'credit_account_id' => (string) Str::uuid7(), 'reservation_id' => (string) Str::uuid7(),
            'credits_cost' => '4.5000',
        ]));
        $custody = $this->scope($this->schools[0], fn () => $task->refresh()->getRawOriginal());
        $targetRows = [];
        foreach ([null, ...$this->schools] as $school) {
            $targetRows[] = [$school, ...$this->rows($school, $this->student, CarbonImmutable::now(), task: $school === $this->schools[0] ? $task : null)];
        }
        [$otherSession, $otherVlm] = $this->rows($this->schools[0], $this->otherStudent, CarbonImmutable::now());
        $otherBefore = [$otherSession->getRawOriginal(), $otherVlm->getRawOriginal()];
        $crisis = AiCrisisEvent::factory()->create(['student_id' => $this->student])->refresh();
        $crisisBefore = $crisis->getRawOriginal();
        $report = $this->scope($this->schools[1], fn () => app(InteractiveErasureHandler::class)->erase($this->student));

        self::assertSame([null, ...$this->schools], $this->visited);
        foreach ($targetRows as [$school, $session, $vlm]) {
            $this->scope($school, function () use ($session, $vlm, $school, $task): void {
                $session->refresh();
                $vlm->refresh();
                self::assertNull($session->attention_avg);
                self::assertSame($school === $this->schools[0] ? $task->id : null, $session->ai_task_id);
                self::assertSame($this->student, $session->student_id);
                self::assertSame($school, $session->school_id);
                self::assertNull($vlm->recognized_text);
                self::assertNull($vlm->raw_response);
                self::assertNull($vlm->image_hash);
                self::assertNull($vlm->current_step);
                self::assertNull($vlm->errors);
                self::assertSame($session->id, $vlm->ai_session_id);
            });
        }
        $this->scope($this->schools[0], function () use ($task, $custody, $otherSession, $otherVlm, $otherBefore): void {
            self::assertSame('4.5000', $task->refresh()->credits_cost);
            self::assertSame($custody, $task->getRawOriginal());
            self::assertSame($otherBefore, [$otherSession->refresh()->getRawOriginal(), $otherVlm->refresh()->getRawOriginal()]);
        });
        self::assertSame($crisisBefore, $crisis->refresh()->getRawOriginal());
        self::assertGreaterThan(0, $report->counts['tasks_retained']);
        self::assertSame(['sessions_anonymized' => 3, 'vlm_derivatives_anonymized' => 3, 'tasks_retained' => 1], $report->counts);
        self::assertSame('anonymize', $report->action);
    }

    private function policy(string $model): RetentionPolicy
    {
        return app(app(LocalLifecycleRegistry::class)->policyClass($model));
    }

    private function scope(?string $school, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), $operation);
    }

    /** @return array{AiSession, AiVlmResult} */
    private function rows(?string $school, string $student, CarbonImmutable $createdAt, AiSessionStatus $status = AiSessionStatus::Ended, ?AiTask $task = null): array
    {
        return $this->scope($school, function () use ($school, $student, $createdAt, $status, $task): array {
            $session = AiSession::query()->create([
                'student_id' => $student, 'school_id' => $school, 'status' => $status,
                'realtime_media_mode' => 'audio_only', 'started_at' => $createdAt,
                'created_at' => $createdAt, 'attention_avg' => '0.8100', 'ai_task_id' => $task?->id,
            ]);
            $vlm = AiVlmResult::query()->create([
                'ai_session_id' => $session->id, 'triggered_at' => $createdAt, 'created_at' => $createdAt,
                'trigger_type' => VlmTriggerType::Manual, 'recognized_text' => 'private transcript',
                'raw_response' => ['transcript' => 'private transcript'], 'image_hash' => str_repeat('a', 64),
                'current_step' => 'private step', 'errors' => ['private error'],
            ]);

            return [$session->refresh(), $vlm->refresh()];
        });
    }

    private function localCatalog(): string
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (self::LOCAL_CAPABILITIES as $capability) {
            if (($catalog['capabilities'][$capability]['available'] ?? null) !== false) {
                throw new \LogicException('Reassess the native retention fixture: '.$capability);
            }
            $catalog['capabilities'][$capability] = ['available' => true, 'owner' => 'ai', 'reason' => 'Named AI-local retention facts only; no Platform scheduler/authority.'];
        }
        $temporary = TestResourceGuard::storageRoot().'/native-interactive-retention-catalog';
        if (! is_dir($temporary.'/bootstrap/catalog')) {
            mkdir($temporary.'/bootstrap/catalog', 0700, true);
        }
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            file_put_contents($temporary.'/bootstrap/catalog/'.$file, json_encode(ServiceCatalog::read($file), JSON_THROW_ON_ERROR));
        }
        file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));

        return $temporary;
    }
}
