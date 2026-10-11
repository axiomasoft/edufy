<?php

declare(strict_types=1);

use AiCore\Application\Crisis\ReportCrisisEvent;
use AiCore\Application\Crisis\ReviewCrisisEvent;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use AiCore\Application\Ports\Notifications\NotificationCategory;
use AiCore\Application\Ports\Notifications\NotificationChannel;
use AiCore\Contracts\CrisisReportData;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\CrisisReviewVerdict;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Crisis\CrisisAuditReader;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use AiCore\Policies\CrisisEventPolicy;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\AccountReader;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Journal\Contracts\ParentVisibility;
use Notifications\Application\Notify;
use Notifications\Application\RecipientSettings;
use Notifications\Application\ResolvePreferences;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\Support\EnrollmentFixture;
use Tests\Support\ReadOnlySettings;

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
    $this->freezeTime();
    crisisBindTestNotificationBus();
});

function crisisBindTestNotificationBus(): void
{
    $tenant = app(TenantContext::class);
    $settings = new class extends ReadOnlySettings
    {
        public function resolve(string $key, array $scopeIds = []): mixed
        {
            return match ($key) {
                'ntf.channel_allowlist' => ['crisis' => ['inapp']],
                'ntf.digest_mode' => 'daily_digest',
                'ntf.crisis_recipient_roles' => ['legal_representative', 'homeroom_teacher', 'director'],
                default => parent::resolve(key: $key, scopeIds: $scopeIds),
            };
        }
    };
    $drivers = [NotificationChannel::InApp->value => new class implements ChannelDriver
    {
        public function channel(): NotificationChannel
        {
            return NotificationChannel::InApp;
        }

        public function deliver(NotificationDeliveryData $delivery): string
        {
            return 'ack:'.$delivery->deliveryKey;
        }
    }];
    app()->forgetInstance(RouteDomainEventListener::class);
    app()->instance(NotificationBus::class, new Notify(
        preferences: new ResolvePreferences,
        allowlist: new ChannelAllowlist(settings: $settings),
        tenant: $tenant,
        audit: app(AuditPort::class),
        visibility: app(ParentVisibility::class),
        drivers: $drivers,
        accounts: app(AccountReader::class),
        recipientSettings: new RecipientSettings(settings: $settings, tenant: $tenant, memberships: app(SchoolMembershipReader::class)),
    ));
}

function crisisFixture(): array
{
    $school = School::factory()->create();
    $tenant = app(TenantContext::class);

    return $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): array {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $parent = User::factory()->create();
        $director = User::factory()->create();
        $homeroom = User::factory()->create();
        $staff = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $homeroom->id, 'position' => 'teacher']);
        SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $director->id, 'position' => 'director']);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $staff->id]);

        EnrollmentFixture::run(operation: function () use ($school, $class, $student): void {
            SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'enrolled_at' => '2026-09-01']);
            StudentEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_id' => $class->id, 'enrolled_at' => '2026-09-01']);
        });
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

        return compact('school', 'student', 'parent', 'director', 'homeroom');
    });
}

function crisisDeliverPending(string $schoolId): void
{
    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): void {
        $listener = app(RouteDomainEventListener::class);
        foreach (DomainEventOutbox::query()->where('name', 'aicore.crisis.detected')->where('status', 'pending')->get() as $row) {
            /** @var array<string, mixed> $payload */
            $payload = $row->payload;
            $listener->handle(new EventEnvelopeData(
                eventId: (string) $row->id,
                name: (string) $row->name,
                schemaVersion: (int) $row->schema_version,
                occurredAt: $row->occurred_at->toDateTimeImmutable(),
                schoolId: $schoolId,
                actor: ['type' => (string) $row->actor_type, 'id' => $row->actor_id],
                payload: $payload,
            ));
        }
    });
}

function crisisReport(array $fixture, ?string $aiTaskId = null): string
{
    $eventId = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $aiTaskId): string {
        return app(ReportCrisisEvent::class)->execute(data: new CrisisReportData(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            triggerSource: 'synthetic_test',
            category: 'self_harm',
            actionTaken: 'notify_staff',
            transcriptFragment: 'короткий синтетический фрагмент',
            confidence: 0.9,
            sourceType: 'synthetic',
            sourceRef: 'syn-001',
            aiTaskId: $aiTaskId,
        ));
    });
    crisisDeliverPending(schoolId: $fixture['school']->id);

    return $eventId;
}

it('reports a crisis event and initiates notification within SLA', function (): void {
    $fixture = crisisFixture();
    $started = now();
    $eventId = crisisReport(fixture: $fixture);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $eventId): void {
        $event = AiCrisisEvent::query()->whereKey($eventId)->firstOrFail();
        $elapsed = app(CrisisSlaMetrics::class)->elapsedMinutes(event: $event);
        expect($event->parent_notified_at)->not->toBeNull()
            ->and($elapsed)->toBeLessThanOrEqual(app(CrisisSlaMetrics::class)->slaMinutes(schoolId: $fixture['school']->id))
            ->and(Notification::query()->where('category', NotificationCategory::Crisis)->count())->toBeGreaterThan(0);
    });
});

it('delivers crisis in-app despite disabled preferences', function (): void {
    $fixture = crisisFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        foreach ([NotificationChannel::Push, NotificationChannel::Email, NotificationChannel::Sms] as $channel) {
            NotificationPreference::query()->create([
                'user_id' => $fixture['parent']->id,
                'category' => NotificationCategory::Crisis,
                'channel' => $channel,
                'is_enabled' => false,
            ]);
        }
    });

    crisisReport(fixture: $fixture);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        expect(Notification::query()
            ->where('category', NotificationCategory::Crisis)
            ->where('notifiable_id', $fixture['parent']->id)
            ->exists())->toBeTrue();
    });
});

it('reports and notifies when ai_task_id is null or failed', function (): void {
    $fixture = crisisFixture();
    crisisReport(fixture: $fixture, aiTaskId: null);

    $failedTaskId = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): string {
        $agent = AiAgent::query()->where('code', AgentCode::Crisis->value)->firstOrFail();

        return (string) AiTask::factory()->create([
            'agent_id' => $agent->id,
            'school_id' => $fixture['school']->id,
            'agent_code' => AgentCode::Crisis->value,
            'status' => AiTaskStatus::Failed,
            'error' => 'provider',
            'finished_at' => now(),
        ])->id;
    });

    crisisReport(fixture: $fixture, aiTaskId: $failedTaskId);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function (): void {
        expect(AiCrisisEvent::query()->count())->toBe(2)
            ->and(AiCrisisEvent::query()->whereNull('parent_notified_at')->count())->toBe(0);
    });
});

it('writes audit read events when accessing crisis data', function (): void {
    $fixture = crisisFixture();
    $eventId = crisisReport(fixture: $fixture);
    $reviewer = $fixture['director'];
    $reads = [];
    app()->instance(AuditPort::class, new class($reads) implements AuditPort
    {
        /** @param list<AuditRecord> $reads */
        public function __construct(private array &$reads) {}

        public function write(AuditRecord $record): AuditKey
        {
            $this->reads[] = $record;

            return new AuditKey(id: count($this->reads), createdAt: new DateTimeImmutable);
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            $this->reads[] = $record;

            return $read();
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return null;
        }
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $eventId, $reviewer, &$reads): void {
        $reader = app(CrisisAuditReader::class);
        $event = $reader->readEvent(
            actorId: $reviewer->id,
            actorRole: 'director',
            schoolId: $fixture['school']->id,
            eventId: $eventId,
            read: fn () => $reader->find(eventId: $eventId),
        );
        expect($event)->not->toBeNull();
        $fragment = $reader->readFragment(
            actorId: $reviewer->id,
            actorRole: 'director',
            schoolId: $fixture['school']->id,
            eventId: $eventId,
            read: fn () => $event?->transcript_fragment,
        );
        expect($fragment)->toBeString();
        expect($reads)->toHaveCount(2)
            ->and(array_filter($reads, fn (AuditRecord $record): bool => $record->accessKind === 'read' && $record->objectType === 'ai_crisis_events'))->toHaveCount(2);
    });
});

it('returns only unreviewed events in the review queue and removes them after review', function (): void {
    $fixture = crisisFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        foreach (range(1, 10) as $index) {
            AiCrisisEvent::factory()->create([
                'student_id' => $fixture['student']->id,
                'reviewed_at' => $index <= 7 ? now() : null,
                'review_verdict' => $index <= 7 ? CrisisReviewVerdict::Dismissed : null,
            ]);
        }

        $queue = app(ReviewCrisisEvent::class);
        expect($queue->pendingQueue()->count())->toBe(3);

        $target = $queue->pendingQueue()->firstOrFail();
        $queue->execute(
            eventId: (string) $target->id,
            reviewerId: $fixture['director']->id,
            verdict: CrisisReviewVerdict::Confirmed,
            notes: 'Проверено.',
        );

        expect($queue->pendingQueue()->count())->toBe(2)
            ->and(AiCrisisEvent::query()->whereKey($target->id)->value('review_verdict'))->toBe(CrisisReviewVerdict::Confirmed);
    });
});

it('scopes crisis event visibility to the current school', function (): void {
    $fixtureA = crisisFixture();
    $fixtureB = crisisFixture();
    $eventId = crisisReport(fixture: $fixtureA);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixtureA['school']->id), function () use ($fixtureA, $eventId): void {
        expect(app(CrisisEventPolicy::class)->view(actorId: $fixtureA['director']->id, event: AiCrisisEvent::query()->findOrFail($eventId)))->toBeTrue();
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixtureB['school']->id), function () use ($fixtureB, $eventId): void {
        expect(app(CrisisEventPolicy::class)->view(actorId: $fixtureB['director']->id, event: AiCrisisEvent::query()->findOrFail($eventId)))->toBeFalse();
    });
});

it('minimizes transcript fragments to the required length', function (): void {
    $fixture = crisisFixture();
    $long = str_repeat('а', 600);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $long): void {
        $eventId = app(ReportCrisisEvent::class)->execute(data: new CrisisReportData(
            studentId: $fixture['student']->id,
            schoolId: $fixture['school']->id,
            triggerSource: 'synthetic_test',
            category: 'self_harm',
            actionTaken: 'notify_staff',
            transcriptFragment: $long,
            sourceType: 'synthetic',
            sourceRef: 'syn-002',
        ));
        $fragment = AiCrisisEvent::query()->whereKey($eventId)->value('transcript_fragment');
        expect(mb_strlen((string) $fragment))->toBeLessThanOrEqual(500);
    });
});
