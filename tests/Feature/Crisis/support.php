<?php

declare(strict_types=1);

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use Billing\Contracts\EntitlementPort;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\AccountReader;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use Journal\Contracts\ParentVisibility;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;
use Notifications\Application\Notify;
use Notifications\Application\RecipientSettings;
use Notifications\Application\ResolvePreferences;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use Tests\Support\ReadOnlySettings;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

function crisisP10Seed(): void
{
    test()->seed([
        SetScopeLevelsSeeder::class,
        SetDefinitionsSeeder::class,
        SchoolOrgScopeLevelsSeeder::class,
        AiAgentsSeeder::class,
        DatabaseSeeder::class,
    ]);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
    crisisP10BindEntitlements();
    crisisP10BindNotificationBus();
}

function crisisP10BindEntitlements(): void
{
    app()->instance(EntitlementPort::class, new class implements EntitlementPort
    {
        public function isAgentEnabled(string $schoolId, string $agentCode): bool
        {
            return true;
        }

        public function creditGrant(string $schoolId): ?string
        {
            return null;
        }
    });
}

function crisisP10BindNotificationBus(): void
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

function crisisP10Fixture(): array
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

function crisisP10DeliverPending(string $schoolId): void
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

function crisisP10BindPrescreenRunner(string $verdict, bool $withRisk = true): void
{
    $delegate = app(AgentRunner::class);
    app()->instance(AgentRunner::class, new class($verdict, $withRisk, $delegate) implements AgentRunner
    {
        public function __construct(private string $verdict, private bool $withRisk, private AgentRunner $delegate) {}

        public function run(AgentRunRequest $request): AgentRunHandle
        {
            if ($request->agentCode === AgentCode::Moderation->value) {
                $taskId = (string) Str::uuid7();
                app(PrescreenVerdictExtractor::class)->remember(taskId: $taskId, payload: array_filter([
                    'verdict' => $this->verdict,
                    'labels' => $this->withRisk ? ['crisis_risk'] : [],
                    'reasons' => $this->verdict === 'reject' ? ['Policy violation'] : null,
                    'case_id' => $this->verdict === 'hold' ? 'case-1' : null,
                ], fn (mixed $value): bool => $value !== null));

                return new AgentRunHandle(taskId: $taskId, status: 'completed', reused: false);
            }

            return $this->delegate->run(request: $request);
        }
    });
}

function crisisP10PrescreenRequest(array $fixture, array $overrides = []): array
{
    return array_merge([
        'school_id' => $fixture['school']->id,
        'student_id' => $fixture['student']->id,
        'actor_id' => $fixture['student']->id,
        'body' => 'тревожный фрагмент переписки',
        'age_band' => 'child',
        'surface' => 'school_messenger',
        'content_ref' => 'msg-ref-001',
        'subject_type' => 'msg_messages',
    ], $overrides);
}
