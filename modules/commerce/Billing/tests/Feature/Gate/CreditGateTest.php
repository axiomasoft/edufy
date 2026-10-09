<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Billing\Application\Gate\ComputeAvailableCredits;
use Billing\Application\Gate\EscalateExpiredReservations;
use Billing\Contracts\CreditGate;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Gate\CreditGateService;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Contracts\NotificationBus;
use Billing\Application\Ports\Notifications\NotificationCategory;
use Notifications\Contracts\NotificationData;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Edufy\Kernel\Events\EventEnvelopeData;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingGate');

beforeEach(function (): void {
    seedBillingGate();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingGate CreditGate', function (): void {
    it('reproduces canon A.7: 75 balance and price 1.0 allow 75 of 120 reserves', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '75.0000');
        $subject = gateSubjectForSchool(school: $school);

        $reserved = 0;
        $denied = 0;

        for ($i = 0; $i < 120; $i++) {
            $decision = gateReserveInTransaction(
                subject: $subject,
                agentCode: 'recommendations',
                estimate: '1.0000',
            );

            if ($decision->isReserved()) {
                $reserved++;
                DB::table('ai_task_slots')->insert([
                    'task_id' => gatePersistTask(accountId: $account->id, schoolId: $school->id, estimate: '1.0000'),
                    'agent_code' => 'recommendations',
                    'subject_type' => 'lsn_lessons',
                    'subject_id' => (string) Str::uuid7(),
                    'credit_account_id' => $account->id,
                    'estimate' => '1.0000',
                    'started_at' => now(),
                    'contour' => 'confirmable',
                ]);
            } else {
                $denied++;
            }
        }

        expect($reserved)->toBe(75)
            ->and($denied)->toBe(45)
            ->and(app(GateMetrics::class)->dailyDenials())->toBeGreaterThanOrEqual(45);
    });

    it('serializes concurrent reserves so balance 10 and estimate 8 allow only one slot', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '10.0000');
        $subject = gateSubjectForSchool(school: $school);
        $created = 0;

        foreach (range(1, 5) as $attempt) {
            $decision = gateReserveInTransaction(
                subject: $subject,
                agentCode: 'recommendations',
                estimate: '8.0000',
            );

            if ($decision->isReserved()) {
                $created++;
                DB::table('ai_task_slots')->insert([
                    'task_id' => gatePersistTask(accountId: $account->id, schoolId: $school->id, estimate: '8.0000'),
                    'agent_code' => 'recommendations',
                    'subject_type' => 'lsn_lessons',
                    'subject_id' => (string) Str::uuid7(),
                    'credit_account_id' => $account->id,
                    'estimate' => '8.0000',
                    'started_at' => now(),
                    'contour' => 'confirmable',
                ]);
            }
        }

        expect($created)->toBe(1);
    });

    it('excludes awaiting_confirmation tasks older than 24 hours while preserving task and slot', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '5.0000');
        gateSetReservationTtlMinutes(minutes: 60);

        $taskId = (string) Str::uuid7();
        app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: function () use ($school, $account, $taskId): void {
                AiTask::factory()->create([
                    'id' => $taskId,
                    'agent_id' => DB::table('ai_agents')->value('id'),
                    'agent_code' => 'recommendations',
                    'school_id' => $school->id,
                    'status' => AiTaskStatus::AwaitingConfirmation->value,
                    'confirm_required' => true,
                    'estimate' => '5.0000',
                    'credits_cost' => '5.0000',
                    'credit_account_id' => $account->id,
                    'created_at' => now()->subHours(25),
                    'updated_at' => now()->subHours(25),
                ]);
            },
        );

        DB::table('ai_task_slots')->insert([
            'task_id' => $taskId,
            'agent_code' => 'recommendations',
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
            'credit_account_id' => $account->id,
            'estimate' => '5.0000',
            'started_at' => now()->subHours(25),
            'contour' => 'confirmable',
        ]);

        $available = app(TenantContext::class)->runPlatform(
            fn () => app(ComputeAvailableCredits::class)->execute(
                account: CreditAccount::query()->whereKey($account->id)->firstOrFail(),
            ),
        );

        expect($available)->toBe('5.0000')
            ->and(DB::table('ai_task_slots')->where('task_id', $taskId)->exists())->toBeTrue();

        $status = app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: fn () => AiTask::query()->whereKey($taskId)->value('status'),
        );

        expect($status)->toBe(AiTaskStatus::AwaitingConfirmation);
    });

    it('escalates expired reservations only once through billing:reservations:escalate', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '10.0000');
        gateSetReservationTtlMinutes(minutes: 30);

        $initiator = User::factory()->create()->id;
        $taskId = (string) Str::uuid7();

        app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: function () use ($school, $account, $initiator, $taskId): void {
                AiTask::factory()->create([
                    'id' => $taskId,
                    'agent_id' => DB::table('ai_agents')->value('id'),
                    'agent_code' => 'recommendations',
                    'school_id' => $school->id,
                    'initiated_by' => $initiator,
                    'status' => AiTaskStatus::AwaitingConfirmation->value,
                    'confirm_required' => true,
                    'estimate' => '1.0000',
                    'credits_cost' => '1.0000',
                    'credit_account_id' => $account->id,
                    'created_at' => now()->subHours(2),
                    'updated_at' => now()->subHours(2),
                ]);
            },
        );

        DB::table('ai_task_slots')->insert([
            'task_id' => $taskId,
            'agent_code' => 'recommendations',
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
            'credit_account_id' => $account->id,
            'initiated_by' => $initiator,
            'estimate' => '1.0000',
            'started_at' => now()->subHours(2),
            'contour' => 'confirmable',
        ]);

        expect(app(EscalateExpiredReservations::class)->execute())->toBe(1);

        app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: function () use ($school, $initiator): void {
                $bus = Mockery::mock(NotificationBus::class);
                $bus->shouldReceive('notify')
                    ->once()
                    ->withArgs(function (string $recipientId, NotificationCategory $category, array $payload, ?string $schoolId) use ($initiator, $school): bool {
                        return $recipientId === $initiator
                            && $category === NotificationCategory::Billing
                            && ($payload['event_name'] ?? null) === 'billing.reservation.expired'
                            && $schoolId === $school->id;
                    })
                    ->andReturnUsing(function (string $recipientId, NotificationCategory $category, array $payload, ?string $schoolId): NotificationData {
                        $notification = Notification::query()->create([
                            'type' => $category->value,
                            'notifiable_type' => User::class,
                            'notifiable_id' => $recipientId,
                            'data' => $payload,
                            'category' => $category,
                            'school_id' => $schoolId,
                        ]);

                        return new NotificationData(
                            id: $notification->id,
                            createdAt: $notification->created_at->toDateTimeImmutable(),
                            recipientId: $recipientId,
                            category: $category->value,
                            payload: $payload,
                            schoolId: $schoolId,
                        );
                    });
                app()->instance(NotificationBus::class, $bus);
                app()->forgetInstance(RouteDomainEventListener::class);

                $listener = app(RouteDomainEventListener::class);
                foreach (DomainEventOutbox::query()->where('name', 'billing.reservation.expired')->get() as $row) {
                    /** @var array<string, mixed> $payload */
                    $payload = $row->payload;
                    $listener->handle(new EventEnvelopeData(
                        eventId: (string) $row->id,
                        name: (string) $row->name,
                        schemaVersion: (int) $row->schema_version,
                        occurredAt: $row->occurred_at->toDateTimeImmutable(),
                        schoolId: $school->id,
                        actor: ['type' => (string) $row->actor_type, 'id' => $row->actor_id],
                        payload: $payload,
                    ));
                }

                expect(Notification::query()->count())->toBe(1);
            },
        );

        expect(app(EscalateExpiredReservations::class)->execute())->toBe(0);
    });

    it('reserves old queued and running tasks but excludes only expired confirmation and terminal tasks', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '20.0000');
        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $account): void {
            foreach ([['queued', 30, '3.0000'], ['running', 30, '4.0000'], ['awaiting_confirmation', 25, '5.0000'], ['awaiting_confirmation', 2, '2.0000'], ['completed', 1, '7.0000']] as [$status, $hours, $estimate]) {
                AiTask::factory()->create(['school_id' => $school->id, 'credit_account_id' => $account->id, 'agent_id' => DB::table('ai_agents')->value('id'), 'agent_code' => 'recommendations', 'status' => $status, 'estimate' => $estimate, 'credits_cost' => $estimate, 'created_at' => now()->subHours($hours)]);
            }
        });
        expect(app(ComputeAvailableCredits::class)->execute($account))->toBe('11.0000');
        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function (): void {
            expect(AiTask::query()->where('status', 'awaiting_confirmation')->count())->toBe(2);
        });
        $index = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'ai_tasks_gate_idx'");
        assert($index instanceof stdClass && is_string($index->indexdef));
        expect($index->indexdef)->toContain('INCLUDE (estimate)')->toContain('awaiting_confirmation');
    });

    it('aggregate explain plan uses the canonical ai_tasks carrier', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '10.0000');
        gateSetReservationTtlMinutes(minutes: 60);

        $plan = app(TenantContext::class)->runPlatform(
            fn () => app(SlotReservationRepository::class)->explainAggregatePlan(
                accountId: $account->id,
                ttlMinutes: 60,
            ),
        );

        expect($plan)->toContain('ai_tasks');
    });

    it('binds a priced CreditGate implementation from Billing', function (): void {
        expect(app(CreditGate::class))->toBeInstanceOf(CreditGateService::class);
    });

    it('denies reserve when no paying account exists for the subject', function (): void {
        $school = School::factory()->create();
        $decision = gateReserveInTransaction(
            subject: gateSubjectForSchool(school: $school),
            agentCode: 'recommendations',
            estimate: '1.0000',
        );

        expect($decision->isDenied())->toBeTrue()
            ->and($decision->reason)->toBe('no_account');
    });

    it('blocks new runs when overdue policy is block_new_ai', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '100.0000');

        app(TenantContext::class)->runPlatform(
            fn () => app(SettingsPort::class)->put(
                key: 'billing.overdue_policy',
                level: 'platform',
                scopeId: null,
                value: 'block_new_ai',
            ),
        );

        DB::table('bil_invoices')->insert([
            'id' => (string) Str::uuid7(),
            'number' => 'INV-1',
            'customer_type' => $account->holder_type,
            'customer_id' => $account->holder_id,
            'status' => InvoiceStatus::Overdue->value,
            'amount' => '100.00',
            'currency' => 'RUB',
            'items' => json_encode([], JSON_THROW_ON_ERROR),
            'due_at' => now()->subDay()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $decision = gateReserveInTransaction(
            subject: gateSubjectForSchool(school: $school),
            agentCode: 'recommendations',
            estimate: '1.0000',
        );

        expect($decision->isDenied())->toBeTrue()
            ->and($decision->reason)->toBe('overdue_invoice');
    });

    it('rejects paid ai_tasks rows without credit_account_id at the database layer', function (): void {
        test()->seed(AiAgentsSeeder::class);
        $agentId = DB::table('ai_agents')->value('id');

        expect(fn () => app(TenantContext::class)->runPlatform(fn () => AiTask::factory()->create([
            'agent_id' => $agentId,
            'agent_code' => 'recommendations',
            'credits_cost' => 1,
            'credit_account_id' => null,
            'status' => AiTaskStatus::Completed->value,
        ])))->toThrow(QueryException::class);
    });
});
