<?php

declare(strict_types=1);

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Models\AiSession;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Contingent\Domain\Models\SchoolEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
    $this->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('SC-TUTOR-001 closes one paid interactive session with one completed run and one consume', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $topic = KbTopic::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($actor, $school, $student): void {
        SchoolEnrollment::factory()->create([
            'school_id' => $school->id,
            'student_id' => $student->id,
        ]);
        Consent::factory()->create([
            'parent_id' => $actor->id,
            'student_id' => $student->id,
            'school_id' => $school->id,
            'type' => 'personal_data',
            'granted' => true,
        ]);
    });
    $account = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create([
        'holder_id' => $school->id,
        'balance' => '20.0000',
    ]));

    $sessionId = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): string => app(StartSession::class)->execute(
        studentId: $student->id,
        schoolId: $school->id,
        topicKey: $topic->topic_key,
        actorId: $actor->id,
    ));

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($account, $actor, $sessionId): void {
        AiSession::query()->whereKey($sessionId)->update(['started_at' => now()->subMinutes(3)]);

        $first = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $actor->id);
        $second = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $actor->id);
        $session = AiSession::query()->findOrFail($sessionId);
        $task = AiTask::query()->findOrFail($session->ai_task_id);

        expect($second)->toBe($first)
            ->and($task->status)->toBe(AiTaskStatus::Completed)
            ->and($task->subject_type)->toBe('ai_session')
            ->and($task->subject_id)->toBe($sessionId)
            ->and(AiTask::query()->where('subject_type', 'ai_session')->where('subject_id', $sessionId)->count())->toBe(1);

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account, $task): void {
            $entry = CreditEntry::query()
                ->whereKey($task->credit_entry_id)
                ->where('account_id', $account->id)
                ->where('entry_type', CreditEntryType::Consume->value)
                ->sole();

            expect($entry->delta)->toBe('-'.$task->credits_cost)
                ->and($entry->reference_id)->toBe($task->id)
                ->and(CreditEntry::query()->where('reference_id', $task->id)->count())->toBe(1);
        });
    });
});
