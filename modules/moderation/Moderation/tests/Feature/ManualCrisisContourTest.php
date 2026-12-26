<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Jobs\OutboxPublishedJob;
use Edufy\Outbox\Relay;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Moderation\Application\Crisis\ManualCrisisEscalation;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;

uses(ServiceTestCase::class, CommittedDatabase::class)->group('k1-real');

require_once dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';

const MANUAL_CONTOUR_STAFF = ['01920000-0000-7000-8000-0000000000b1', '01920000-0000-7000-8000-0000000000b2'];
const MANUAL_CONTOUR_TEACHER = '01920000-0000-7000-8000-0000000000b3';
const MANUAL_CONTOUR_INACTIVE = '01920000-0000-7000-8000-0000000000b4';

beforeEach(function (): void {
    Queue::fake([OutboxPublishedJob::class]);
    $this->school = (string) Str::uuid7();
    $this->owners = new OwnerApplications;
    OwnerRuntimeFixture::connect();
    OwnerRuntimeFixture::resetTransport('moderation');
    OwnerRuntimeFixture::resetTransport('notifications');
});

afterEach(function (): void {
    $this->owners?->stop();
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function manualContourOwners(): array
{
    test()->owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/manual-crisis.php', ['action' => 'configure']);
    $owners = test()->owners;
    $owners->run('school', 'modules/school/Contingent/tests/Fixtures/manual-crisis.php', ['school' => test()->school, 'staff' => [
        ['id' => MANUAL_CONTOUR_STAFF[0], 'position' => 'director', 'active' => true],
        ['id' => MANUAL_CONTOUR_STAFF[1], 'position' => 'admin', 'active' => true],
        ['id' => MANUAL_CONTOUR_TEACHER, 'position' => 'teacher', 'active' => true],
        ['id' => MANUAL_CONTOUR_INACTIVE, 'position' => 'director', 'active' => false],
    ]]);
    $identityAddress = OwnerApplications::address();
    $schoolAddress = OwnerApplications::address();
    $notifySecret = bin2hex(random_bytes(24));
    $schoolSecret = bin2hex(random_bytes(24));
    $credential = fn (string $caller, string $secret, array $ops): array => ['caller' => $caller, 'sha256' => hash('sha256', $secret),
        'operations' => $ops, 'testing' => true];
    $owners->serve('identity', [$credential('notifications', $notifySecret, ['identity.contacts.resolve'])], [], $identityAddress);
    $owners->serve('school', [$credential('notifications', $schoolSecret, ['school.audience.resolve'])], [], $schoolAddress);

    return ['NOTIFICATIONS_IDENTITY_URL' => 'http://'.$identityAddress, 'NOTIFICATIONS_IDENTITY_CREDENTIAL' => $notifySecret,
        'NOTIFICATIONS_SCHOOL_URL' => 'http://'.$schoolAddress, 'NOTIFICATIONS_SCHOOL_CREDENTIAL' => $schoolSecret];
}

function manualContourSignal(bool $moderator = false): Report
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school), function () use ($moderator): Report {
        // Accepted local queue row; complaint actor admission has separate owner-boundary tests.
        $report = Report::factory()->create(['school_id' => test()->school, 'reason' => 'danger',
            'reportable_id' => null, 'reportable_ref' => 'private-content', 'comment' => 'Private report text']);
        if ($moderator) {
            app(ManualCrisisEscalation::class)->fromModeratorCrisisDecision($report, null, null, MANUAL_CONTOUR_STAFF[0]);
        } else {
            app(ManualCrisisEscalation::class)->fromDangerReport($report, null);
        }

        return $report;
    });
}

function manualContourDeliver(array $env): array
{
    return test()->owners->run('notifications', 'modules/notifications/Notifications/tests/Fixtures/manual-crisis.php',
        ['school' => test()->school, 'staff' => MANUAL_CONTOUR_STAFF], $env);
}

it('commits native inboxes for every current admin and director with optional AI and Commerce absent', function (): void {
    $env = manualContourOwners();
    $report = manualContourSignal();
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('moderation_runtime')
        ->and($report->status)->toBe(ReportStatus::Open)
        ->and(app(Relay::class)->publishPending())->toBe(1);
    $result = manualContourDeliver($env);
    expect($result['login'])->toBe('notifications_runtime')->and($result['received'])->toBe(1)
        ->and($result['delivery'])->toBe(['delivered' => 1, 'unresolved' => 0])
        ->and(array_column($result['rows'], 'notifiable_id'))->toBe(MANUAL_CONTOUR_STAFF)
        ->and($result['ai_receipts'])->toBe(0);
    foreach ($result['rows'] as $row) {
        expect($row['data'])->toHaveCount(3)->toHaveKeys(['event_id', 'event_name', 'report_id'])
            ->and($row['data']['report_id'])->toBe($report->id);
    }
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school),
        fn () => app(ManualCrisisEscalation::class)->fromDangerReport($report, null));
    expect(app(Relay::class)->publishPending())->toBe(0);
    $duplicate = manualContourDeliver($env);
    expect($duplicate['received'])->toBe(0)->and($duplicate['rows'])->toBe($result['rows'])
        ->and($duplicate['delivery'])->toBe(['delivered' => 0, 'unresolved' => 0]);
});

it('keeps a moderator signal uncertain after current Identity revocation then resumes with current School staff', function (): void {
    $env = manualContourOwners();
    manualContourSignal(moderator: true);
    $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php',
        ['action' => 'revoke', 'parent' => MANUAL_CONTOUR_STAFF[1], 'blocked' => true]);
    app(Relay::class)->publishPending();
    $failed = manualContourDeliver($env);
    expect($failed['rows'])->toBe([])->and($failed['delivery'])->toBe(['delivered' => 0, 'unresolved' => 1]);
    // The blocked account is no longer a required admin at recovery; do not deliver to a stale stored roster.
    $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/manual-crisis.php', ['school' => $this->school, 'staff' => [
        ['id' => MANUAL_CONTOUR_STAFF[1], 'position' => 'teacher', 'active' => true],
    ]]);
    $recovered = manualContourDeliver($env);
    expect($recovered['delivery'])->toBe(['delivered' => 1, 'unresolved' => 0])
        ->and(array_column($recovered['rows'], 'notifiable_id'))->toBe([MANUAL_CONTOUR_STAFF[0]])
        ->and($recovered['ai_receipts'])->toBe(0);
});
