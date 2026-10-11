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
use Billing\Domain\Models\CreditAccount;
use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use PHPUnit\Framework\Attributes\Test;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Infrastructure\Isolation\PerimeterModelList;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;
use Tests\TestCase;

require_once __DIR__.'/support.php';
require_once __DIR__.'/../Compliance/support.php';

final class InteractiveRetentionTest extends TestCase
{
    use DatabaseMigrations;

    private TenantContext $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantContext::class);
        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
        $this->seed(SchoolOrgScopeLevelsSeeder::class);
        $this->seed(AiAgentsSeeder::class);
        app(EnsureTaskPartitions::class)->execute();
        config(['aicore.llm.driver' => 'fake']);
    }

    protected function tearDown(): void
    {
        $this->tenant->clear();
        parent::tearDown();
    }

    #[Test]
    public function interactive_retention_floor_zero_runs_and_deletes_nothing(): void
    {
        $school = aiLifecycleSchool();
        $student = User::factory()->create();
        $sessionId = aiInSchool($school->id, function () use ($school, $student): string {
            $session = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Ended,
                'realtime_media_mode' => 'audio_only',
                'started_at' => now()->subDays(40),
                'attention_avg' => '0.4200',
            ]);
            $session->forceFill(['created_at' => CarbonImmutable::now()->subDays(40)])->save();
            AiVlmResult::query()->create([
                'ai_session_id' => $session->id,
                'triggered_at' => now()->subDays(40),
                'trigger_type' => VlmTriggerType::Manual,
                'recognized_text' => 'стенограмма',
                'created_at' => CarbonImmutable::now()->subDays(40),
            ]);

            return $session->id;
        });

        $sessions = app(RunRetentionPurge::class)->execute(contour: 'ai_sessions')['ai_sessions'];
        $vlm = app(RunRetentionPurge::class)->execute(contour: 'ai_vlm_results')['ai_vlm_results'];

        $this->assertSame(0, $sessions['purged']);
        $this->assertGreaterThan(0, $sessions['candidates']);
        $this->assertSame(0, $vlm['purged']);
        $this->assertTrue(aiInSchool($school->id, fn (): bool => AiSession::query()->whereKey($sessionId)->exists()));
        $this->assertTrue(AiVlmResult::query()->where('ai_session_id', $sessionId)->exists());
    }

    #[Test]
    public function interactive_retention_deletes_only_expired_rows(): void
    {
        $school = aiLifecycleSchool();
        $student = User::factory()->create();
        [$oldId, $freshId] = aiInSchool($school->id, function () use ($school, $student): array {
            $old = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Ended,
                'realtime_media_mode' => 'audio_only',
                'started_at' => now()->subDays(40),
            ]);
            $fresh = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Active,
                'realtime_media_mode' => 'audio_only',
                'started_at' => now(),
            ]);
            $old->forceFill(['created_at' => CarbonImmutable::now()->subDays(40)])->save();
            $expired = AiVlmResult::query()->create([
                'ai_session_id' => $old->id,
                'triggered_at' => now()->subDays(40),
                'trigger_type' => VlmTriggerType::Manual,
            ]);
            $expired->forceFill(['created_at' => CarbonImmutable::now()->subDays(40)])->save();
            AiVlmResult::query()->create([
                'ai_session_id' => $fresh->id,
                'triggered_at' => now(),
                'trigger_type' => VlmTriggerType::Manual,
            ]);

            return [$old->id, $fresh->id];
        });

        $this->tenant->runFor(TenantKey::platform(), function (): void {
            app(SettingsPort::class)->put(key: 'privacy.ai_session_retention_days', level: 'platform', scopeId: null, value: 30);
            app(SettingsPort::class)->put(key: 'privacy.ai_vlm_result_retention_days', level: 'platform', scopeId: null, value: 30);
        });

        $vlm = app(RunRetentionPurge::class)->execute(contour: 'ai_vlm_results')['ai_vlm_results'];
        $sessions = app(RunRetentionPurge::class)->execute(contour: 'ai_sessions')['ai_sessions'];

        $this->assertSame(1, $sessions['purged']);
        $this->assertSame(1, $vlm['purged']);
        $this->assertFalse(aiInSchool($school->id, fn (): bool => AiSession::query()->whereKey($oldId)->exists()));
        $this->assertTrue(aiInSchool($school->id, fn (): bool => AiSession::query()->whereKey($freshId)->exists()));
        $this->assertTrue(AiVlmResult::query()->where('ai_session_id', $freshId)->exists());
    }

    #[Test]
    public function interactive_retention_retains_cross_border_evidence(): void
    {
        $author = User::factory()->create();
        $recipient = crossBorderRecipient(author: $author, status: AdequacyStatus::Unknown);
        crossBorderNotification(
            author: $author,
            recipient: $recipient,
            submittedAt: new DateTimeImmutable('2026-09-01'),
            verdict: RknVerdict::Pending,
        );

        $registry = app(DataLifecycleRegistry::class);
        $recipients = app(RunRetentionPurge::class)->execute(contour: 'ai_cross_border_recipients')['ai_cross_border_recipients'];
        $notifications = app(RunRetentionPurge::class)->execute(contour: 'ai_cross_border_notifications')['ai_cross_border_notifications'];

        $this->assertSame('retain', $registry->policyFor(model: AiCrossBorderRecipient::class)->mechanism());
        $this->assertContains(CrossBorderEvidenceRetentionPolicy::BASIS, $registry->policyFor(model: AiCrossBorderRecipient::class)->guards());
        $this->assertSame('retain', $registry->policyFor(model: AiCrossBorderNotification::class)->mechanism());
        $this->assertInstanceOf(CrisisRetentionPolicy::class, $registry->policyFor(model: AiCrisisEvent::class));
        $this->assertInstanceOf(AiSessionRetentionPolicy::class, $registry->policyFor(model: AiSession::class));
        $this->assertInstanceOf(AiVlmResultRetentionPolicy::class, $registry->policyFor(model: AiVlmResult::class));
        $this->assertSame(0, $recipients['purged']);
        $this->assertSame(0, $notifications['purged']);
        $this->assertTrue(AiCrossBorderRecipient::query()->whereKey($recipient->id)->exists());
        $this->assertSame(1, AiCrossBorderNotification::query()->count());
        $this->assertContains(AiSession::class, PerimeterModelList::explicit());
        $this->assertContains(AiVlmResult::class, PerimeterModelList::explicit());
    }

    #[Test]
    public function interactive_erasure_clears_derivatives_and_keeps_task_spend(): void
    {
        $school = aiLifecycleSchool();
        $student = User::factory()->create();
        $account = $this->tenant->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create([
            'holder_id' => $school->id,
            'balance' => '20.0000',
        ]));
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'student_id' => $student->id,
            'credit_account_id' => $account->id,
            'credits_cost' => '4.5000',
        ]);
        $sessionId = aiInSchool($school->id, function () use ($school, $student, $task): string {
            $session = AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Ended,
                'realtime_media_mode' => 'audio_only',
                'started_at' => now(),
                'attention_avg' => '0.8100',
                'ai_task_id' => $task->id,
            ]);
            AiVlmResult::query()->create([
                'ai_session_id' => $session->id,
                'triggered_at' => now(),
                'trigger_type' => VlmTriggerType::Manual,
                'recognized_text' => 'стенограмма ребёнка',
                'raw_response' => ['transcript' => 'стенограмма ребёнка'],
            ]);

            return $session->id;
        });

        $report = app(InteractiveErasureHandler::class)->erase(subjectUserId: $student->id);
        $session = aiInSchool($school->id, fn (): AiSession => AiSession::query()->findOrFail($sessionId));
        $vlm = AiVlmResult::query()->where('ai_session_id', $sessionId)->firstOrFail();
        $kept = aiInSchool($school->id, fn (): AiTask => AiTask::query()->findOrFail($task->id));

        $this->assertNull($session->attention_avg);
        $this->assertSame($task->id, $session->ai_task_id);
        $this->assertNull($vlm->recognized_text);
        $this->assertNull($vlm->raw_response);
        $this->assertSame('4.5000', $kept->credits_cost);
        $this->assertGreaterThan(0, $report->counts['tasks_retained']);
        $this->assertSame('anonymize', $report->action);
    }
}
