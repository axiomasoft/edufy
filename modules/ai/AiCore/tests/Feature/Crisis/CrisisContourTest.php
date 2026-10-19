<?php

declare(strict_types=1);

use AiCore\Application\Crisis\ApplyCrisisInboxReceipt;
use AiCore\Application\Crisis\ReportCrisisEvent;
use AiCore\Application\Crisis\ReviewCrisisEvent;
use AiCore\Application\Interactive\ReadCrisisEvent;
use AiCore\Contracts\CrisisReportData;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Enums\CrisisReviewVerdict;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Crisis\CrisisSlaMetrics;
use AiCore\Infrastructure\Detectors\CrisisEventWithoutNotificationDetector;
use AiCore\Policies\CrisisEventPolicy;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\CrisisAccessWorld;
use AiCore\Tests\Support\LocalAuditRow;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class)->group('k1-real');

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

const CONTOUR_STUDENT = '01920000-0000-7000-8000-0000000000b1';
const CONTOUR_PARENTS = ['01920000-0000-7000-8000-0000000000b2', '01920000-0000-7000-8000-0000000000b3'];
const CONTOUR_DIRECTOR = '01920000-0000-7000-8000-0000000000b4';

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->school = (string) Str::uuid7();
    AiPolicy::forSchool($this->school);
    $this->owners = new OwnerApplications;
    $this->seed(AiAgentsSeeder::class);
    OwnerRuntimeFixture::connect();
    OwnerRuntimeFixture::resetTransport('aicore');
    OwnerRuntimeFixture::resetTransport('notifications');
});

afterEach(function (): void {
    $this->owners?->stop();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function contourReport(?string $task = null): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school), fn () => app(ReportCrisisEvent::class)->execute(new CrisisReportData(
        studentId: CONTOUR_STUDENT, schoolId: test()->school, triggerSource: 'synthetic_test', category: 'self_harm',
        actionTaken: 'notify_staff', transcriptFragment: str_repeat('а', 600), sourceType: 'synthetic', sourceRef: 'native-contour', aiTaskId: $task,
    )));
}

function contourOwners(): array
{
    $owners = test()->owners;
    expect($owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php',
        ['action' => 'parents', 'student' => CONTOUR_STUDENT, 'parents' => CONTOUR_PARENTS])['linked'])->toBe(2);
    expect($owners->run('school', 'modules/school/Contingent/tests/Fixtures/crisis-inbox.php',
        ['school' => test()->school, 'student' => CONTOUR_STUDENT, 'director' => CONTOUR_DIRECTOR])['school'])->toBe(test()->school);
    $identityAddress = OwnerApplications::address();
    $schoolAddress = OwnerApplications::address();
    $notifySecret = bin2hex(random_bytes(24));
    $schoolSecret = bin2hex(random_bytes(24));
    $identitySecret = bin2hex(random_bytes(24));
    $aiSecret = bin2hex(random_bytes(24));
    $credential = fn (string $caller, string $secret, array $ops): array => ['caller' => $caller, 'sha256' => hash('sha256', $secret), 'operations' => $ops, 'testing' => true];
    $owners->serve('identity', [
        $credential('notifications', $notifySecret, ['identity.contacts.resolve', 'identity.crisis_stakeholder_reader.recipient_user_ids']),
        $credential('school', $schoolSecret, ['identity.parent_relationship_reader.parents_for_students', 'identity.parent_relationship_reader.student_ids_for_parent']),
        $credential('ai', $aiSecret, ['identity.school_membership_reader.in_school', 'identity.crisis_stakeholder_reader.recipient_user_ids']),
    ], ['IDENTITY_SCHOOL_URL' => 'http://'.$schoolAddress, 'IDENTITY_SCHOOL_CREDENTIAL' => $identitySecret], $identityAddress);
    $owners->serve('school', [$credential('identity', $identitySecret, ['school.crisis_stakeholder_reader.recipient_user_ids', 'school.school_membership_reader.in_school'])],
        ['SCHOOL_IDENTITY_URL' => 'http://'.$identityAddress, 'SCHOOL_IDENTITY_CREDENTIAL' => $schoolSecret], $schoolAddress);
    $env = ['NOTIFICATIONS_IDENTITY_URL' => 'http://'.$identityAddress, 'NOTIFICATIONS_IDENTITY_CREDENTIAL' => $notifySecret];
    putenv('AI_IDENTITY_URL=http://'.$identityAddress);
    putenv('AI_IDENTITY_CREDENTIAL='.$aiSecret);
    expect($owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php',
        ['action' => 'configure', 'school' => test()->school, 'parents' => CONTOUR_PARENTS], $env)['configured'])->toBeTrue();

    return $env;
}

it('delivers a real native inbox despite disabled preferences without task or consent and records only the owner receipt within SLA', function (): void {
    $env = contourOwners();
    expect(app(CrisisEventWithoutNotificationDetector::class)->eventIds())->toBe([]);
    $id = contourReport();
    $event = AiCrisisEvent::query()->findOrFail($id);
    expect($event->parent_notified_at)->toBeNull()
        ->and(app(CrisisEventWithoutNotificationDetector::class)->eventIds())->toBe([$id])
        ->and(mb_strlen($event->transcript_fragment))->toBe(500)
        ->and(DB::selectOne('SELECT session_user AS login')->login)->toBe('ai_runtime')
        ->and(app(Relay::class)->publishPending())->toBeGreaterThanOrEqual(1);
    $result = $this->owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php',
        ['action' => 'deliver', 'school' => $this->school], $env);
    expect($result['login'])->toBe('notifications_runtime')->and($result['parents'])->toBe(CONTOUR_PARENTS)
        ->and($result['delivery'])->toBe(['delivered' => 1, 'unresolved' => 0]);
    expect($event->refresh()->parent_notified_at)->toBeNull();
    expect(app(Relay::class)->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20))->toBe(1);
    $event->refresh();
    expect($event->notification_receipt_event_id)->not->toBeNull()->and($event->parent_notified_at)->not->toBeNull()
        ->and(app(CrisisEventWithoutNotificationDetector::class)->eventIds())->toBe([])
        ->and(app(CrisisSlaMetrics::class)->isBreached($event, $this->school))->toBeFalse();
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($id): void {
        $reader = app(ReadCrisisEvent::class);
        expect($reader->readEvent(CONTOUR_DIRECTOR, 'director', $this->school, $id)?->id)->toBe($id)
            ->and($reader->readFragment(CONTOUR_DIRECTOR, 'director', $this->school, $id))->toBe(str_repeat('а', 500))
            ->and($reader->readEvent(CONTOUR_STUDENT, 'director', $this->school, $id))->toBeNull();
        $reads = LocalAuditRow::query()->where('object_id', $id)->where('access_kind', 'read')->get();
        expect($reads)->toHaveCount(2);
        foreach ($reads as $read) {
            expect($read->actor_id)->toBe(CONTOUR_DIRECTOR)->and($read->actor_role)->toBe('director')
                ->and($read->payload)->not->toContain('transcript_fragment', str_repeat('а', 20));
        }
    });
    $otherSchool = (string) Str::uuid7();
    $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/crisis-inbox.php',
        ['school' => $otherSchool, 'student' => CONTOUR_PARENTS[1], 'director' => CONTOUR_PARENTS[0]]);
    app(TenantContext::class)->runFor(new TenantKey('school', $otherSchool), function () use ($id, $otherSchool): void {
        expect(app(ReadCrisisEvent::class)->readEvent(CONTOUR_PARENTS[0], 'director', $otherSchool, $id))->toBeNull();
    });
    $duplicate = $this->owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php',
        ['action' => 'deliver', 'school' => $this->school], $env);
    expect($duplicate['parents'])->toBe(CONTOUR_PARENTS)->and($duplicate['delivery']['delivered'])->toBe(0)
        ->and(app(Relay::class)->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20))->toBe(0);
});

it('retains uncertain native delivery after current Identity contact revocation and resumes without a synthetic receipt', function (): void {
    $env = contourOwners();
    $id = contourReport();
    $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php', ['action' => 'revoke', 'parent' => CONTOUR_PARENTS[1], 'blocked' => true]);
    app(Relay::class)->publishPending();
    $deliver = fn () => $this->owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php',
        ['action' => 'deliver', 'school' => $this->school], $env);
    try {
        $failed = $deliver();
        expect($failed['parents'])->toBe([])->and($failed['delivery'])->toBe(['delivered' => 0, 'unresolved' => 1])
            ->and(app(Relay::class)->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20))->toBe(0)
            ->and(AiCrisisEvent::query()->findOrFail($id)->parent_notified_at)->toBeNull();
    } finally {
        $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php', ['action' => 'revoke', 'parent' => CONTOUR_PARENTS[1], 'blocked' => false]);
    }
    expect($deliver()['parents'])->toBe(CONTOUR_PARENTS)
        ->and(app(Relay::class)->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20))->toBe(1)
        ->and(AiCrisisEvent::query()->findOrFail($id)->parent_notified_at)->not->toBeNull();
});

it('reports and delivers after a failed optional AI task', function (): void {
    $task = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => AiTask::factory()->create([
        'school_id' => $this->school, 'agent_id' => AiAgent::query()->where('code', AgentCode::Crisis->value)->sole()->id,
        'agent_code' => AgentCode::Crisis->value, 'status' => AiTaskStatus::Failed, 'error' => 'provider', 'finished_at' => now(),
    ]));
    $env = contourOwners();
    $id = contourReport($task->id);
    app(Relay::class)->publishPending();
    $delivered = $this->owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/crisis-inbox.php',
        ['action' => 'deliver', 'school' => $this->school], $env);
    expect($delivered['parents'])->toBe(CONTOUR_PARENTS)->and(app(Relay::class)->consumeLocal(ApplyCrisisInboxReceipt::CONSUMER, 20))->toBe(1)
        ->and(AiCrisisEvent::query()->findOrFail($id)->parent_notified_at)->not->toBeNull();
});

it('preserves the native review queue and checks current school object permission', function (): void {
    $world = CrisisAccessWorld::bind();
    $world->enroll($this->school, CONTOUR_STUDENT);
    $world->director($this->school, CONTOUR_DIRECTOR);
    app()->forgetInstance(CrisisEventPolicy::class);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        foreach (range(1, 10) as $index) {
            AiCrisisEvent::factory()->create(['student_id' => CONTOUR_STUDENT,
                'reviewed_at' => $index <= 7 ? now() : null, 'review_verdict' => $index <= 7 ? CrisisReviewVerdict::Dismissed : null]);
        }
        $queue = app(ReviewCrisisEvent::class);
        expect($queue->pendingQueue())->toHaveCount(3);
        $target = $queue->pendingQueue()->firstOrFail();
        expect(fn () => $queue->execute($target->id, CONTOUR_PARENTS[0], CrisisReviewVerdict::Confirmed))->toThrow(LogicException::class);
        expect($target->refresh()->reviewed_at)->toBeNull();
        $queue->execute($target->id, CONTOUR_DIRECTOR, CrisisReviewVerdict::Confirmed, 'Проверено.');
        expect($queue->pendingQueue())->toHaveCount(2)->and($target->refresh()->review_verdict)->toBe(CrisisReviewVerdict::Confirmed);
    });
});
