<?php

declare(strict_types=1);

use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once dirname(__DIR__, 2).'/Support/functions.php';

/** School producer boundary: school.club_membership.read/change (auth and scope). */
const CLUB_MEMBERSHIP_BEARER = 'school-club-membership-bearer-0001';

const CLUB_MEMBERSHIP_OPERATIONS = ['school.club_membership.read', 'school.club_membership.change'];

beforeEach(function (): void {
    clubsOwnerWorld($this, ['clubs.student_self_enroll' => true]);
    config()->set('school.wire.credentials', [
        ['caller' => 'community', 'sha256' => hash('sha256', CLUB_MEMBERSHIP_BEARER), 'testing' => true, 'operations' => CLUB_MEMBERSHIP_OPERATIONS],
        ['caller' => 'notifications', 'sha256' => hash('sha256', 'school-club-other-bearer-00000001'), 'testing' => true, 'operations' => ['school.enrollment.verify']],
    ]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

afterEach(function (): void {
    clubsOwnerRestore();
});

/** @param array<string, mixed> $payload */
function clubMembershipWire(string $path, string $purpose, ?string $scope, array $payload, ?string $bearer = CLUB_MEMBERSHIP_BEARER, string $type = 'school', ?string $operationId = null): TestResponse
{
    $client = $bearer === null ? test()->flushHeaders() : test()->withToken($bearer);

    return $client->postJson('/internal/v1/'.$path, [
        'operation_id' => $operationId ?? (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $type, 'owner' => 'school', 'id' => $scope, 'purpose' => $purpose],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

it('reads membership, leadership and school facts with a revision that follows every transition', function (): void {
    $school = clubsSchool();
    $other = clubsSchool();
    [$student, $leaver] = [clubsAccount(), clubsAccount()];
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $read = fn (string $actor, ?string $in = null, ?string $claimed = 'same') => clubMembershipWire('club-membership/read', 'club_membership.read', $in ?? $school->id,
        ['club_id' => $club->id, 'actor_id' => $actor] + ($claimed === 'same' ? ['school_id' => $school->id] : ($claimed === null ? [] : ['school_id' => $claimed])));

    $none = $read($student->id);
    expect($none->status())->toBe(200, (string) $none->getContent())
        ->and($none->json('data.result'))->toBe(['belongs_to_school' => true, 'active_member' => false, 'can_lead' => false, 'revision' => 0])
        ->and($read($student->id, claimed: null)->json('data.result.belongs_to_school'))->toBeNull();

    $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id, 'school_id' => $school->id, 'student_id' => $student->id, 'created_by' => $student->id, 'status' => 'active', 'joined_at' => now(),
    ]));
    expect($read($student->id)->json('data.result'))->toBe(['belongs_to_school' => true, 'active_member' => true, 'can_lead' => false, 'revision' => 2])
        ->and($read($student->id, $other->id, claimed: $other->id)->json('data.result'))->toBe(['belongs_to_school' => false, 'active_member' => false, 'can_lead' => false, 'revision' => 0])
        ->and($read($leaver->id)->json('data.result.revision'))->toBe(0);
});

it('joins and leaves as the student with the owner policy and answers the new revision', function (): void {
    $school = clubsSchool();
    $student = clubsAccount();
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $change = fn (string $action) => clubMembershipWire('club-membership/change', 'club_membership.change', $school->id, ['club_id' => $club->id, 'student_id' => $student->id, 'action' => $action]);

    $join = $change('join');
    expect($join->status())->toBe(200, (string) $join->getContent())->and($join->json('data.result.revision'))->toBe(1)
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): string => ClubMember::query()->where('student_id', $student->id)->firstOrFail()->status->value))->toBe('pending');
    expect($change('join')->json('data.result.revision'))->toBe(1)
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): int => ClubMember::query()->where('student_id', $student->id)->count()))->toBe(1);

    $leave = $change('leave');
    expect($leave->status())->toBe(200, (string) $leave->getContent())->and($leave->json('data.result.revision'))->toBe(2)
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): string => ClubMember::query()->where('student_id', $student->id)->firstOrFail()->status->value))->toBe('left')
        ->and($change('leave')->json('data.result.revision'))->toBe(2);
});

it('replays the same operation_id once without a second owner write and refuses a changed input under it', function (): void {
    $school = clubsSchool();
    $student = clubsAccount();
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $operation = (string) Str::uuid7();
    $payload = ['club_id' => $club->id, 'student_id' => $student->id, 'action' => 'join'];
    $members = fn (): int => $tenant->runFor(new TenantKey('school', $school->id), fn (): int => ClubMember::query()->where('student_id', $student->id)->count());

    $first = clubMembershipWire('club-membership/change', 'club_membership.change', $school->id, $payload, operationId: $operation);
    expect($first->status())->toBe(200, (string) $first->getContent())->and($members())->toBe(1);

    $replay = clubMembershipWire('club-membership/change', 'club_membership.change', $school->id, $payload, operationId: $operation);
    expect($replay->status())->toBe(200, (string) $replay->getContent())
        ->and($replay->headers->get('Edufy-Idempotent-Replay'))->toBe('true')
        ->and($replay->json('data.result'))->toEqual($first->json('data.result'))
        ->and($members())->toBe(1);

    $changed = clubMembershipWire('club-membership/change', 'club_membership.change', $school->id, ['action' => 'leave'] + $payload, operationId: $operation);
    expect($changed->status())->toBe(409, (string) $changed->getContent())
        ->and($changed->json('code'))->toBe('idempotency_conflict')
        ->and($members())->toBe(1);
});

it('keeps tenant denial: foreign club unknown, platform scope and malformed payload refused', function (): void {
    $school = clubsSchool();
    $other = clubsSchool();
    $student = clubsAccount();
    $club = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $payload = ['club_id' => $club->id, 'student_id' => $student->id, 'action' => 'join'];

    expect(clubMembershipWire('club-membership/change', 'club_membership.change', $other->id, $payload)->status())->toBe(404)
        ->and(clubMembershipWire('club-membership/change', 'club_membership.change', null, $payload, type: 'platform')->status())->toBe(403)
        ->and(clubMembershipWire('club-membership/change', 'club_membership.change', $school->id, ['action' => 'kick'] + $payload)->status())->toBe(422)
        ->and(clubMembershipWire('club-membership/read', 'club_membership.read', $school->id, ['club_id' => $club->id, 'actor_id' => 'x'])->status())->toBe(422)
        ->and(clubMembershipWire('club-membership/read', 'club_membership.read', $school->id, ['club_id' => $club->id, 'actor_id' => $student->id, 'school_id' => $other->id])->status())->toBe(403)
        ->and(clubMembershipWire('club-membership/read', 'club_membership.read', null, ['club_id' => $club->id, 'actor_id' => $student->id], type: 'platform')->status())->toBe(403);
});

it('refuses a missing bearer with 401 and a bearer without the operation with 403 on every club read and change route', function (): void {
    $school = clubsSchool();
    $id = (string) Str::uuid7();
    $routes = [
        'club-membership/read' => ['club_membership.read', ['club_id' => $id, 'actor_id' => $id]],
        'club-membership/change' => ['club_membership.change', ['club_id' => $id, 'student_id' => $id, 'action' => 'join']],
    ];
    foreach ($routes as $path => [$purpose, $payload]) {
        expect(clubMembershipWire($path, $purpose, $school->id, $payload, bearer: null)->status())->toBe(401, $path)
            ->and(clubMembershipWire($path, $purpose, $school->id, $payload, bearer: 'school-club-other-bearer-00000001')->status())->toBe(403, $path);
    }
});

/** The arbitrary caller transaction a leftover prepared observation could have been adopted by. */
function clubMembershipTransactionWithdraw(string $schoolId, string $studentId, string $clubId): Throwable|string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($studentId, $clubId): Throwable|string {
        $member = ClubMember::query()->where('club_id', $clubId)->where('student_id', $studentId)->where('status', 'pending')->firstOrFail();
        try {
            DB::transaction(fn () => app(ClubMembershipService::class)->withdraw($member->id, $studentId));
        } catch (LogicException $refused) {
            return $refused;
        }

        return 'executed';
    });
}

it('does not let a 409 or a retained replay leave an observation for an arbitrary same-scope caller transaction', function (): void {
    $school = clubsSchool();
    $student = clubsAccount();
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $payload = ['club_id' => $club->id, 'student_id' => $student->id];
    $state = fn (): array => $tenant->runFor(new TenantKey('school', $school->id), fn (): array => [
        ClubMember::query()->where('status', 'pending')->count(), ClubMember::query()->whereNotNull('left_at')->count(),
    ]);
    $change = fn (string $action, ?string $operation = null) => clubMembershipWire('club-membership/change', 'club_membership.change', $school->id, ['action' => $action] + $payload, operationId: $operation);

    // 409: join under X, then leave under the same X prepares a withdraw observation that change() never consumes.
    $x = (string) Str::uuid7();
    expect($change('join', $x)->status())->toBe(200);
    expect($change('leave', $x)->status())->toBe(409);
    $before = $state();
    $refused = clubMembershipTransactionWithdraw($school->id, $student->id, $club->id);
    expect($refused)->toBeInstanceOf(LogicException::class)->and($state())->toBe($before);

    // Retained replay: leave under Y, join again, replay Y: the replay is stored, but prepare saw the new pending row.
    $y = (string) Str::uuid7();
    expect($change('leave', $y)->status())->toBe(200);
    expect($change('join')->status())->toBe(200);
    $replay = $change('leave', $y);
    expect($replay->status())->toBe(200)->and($replay->headers->get('Edufy-Idempotent-Replay'))->toBe('true');
    $before = $state();
    $refused = clubMembershipTransactionWithdraw($school->id, $student->id, $club->id);
    expect($refused)->toBeInstanceOf(LogicException::class)->and($state())->toBe($before);

    // The live wire path still completes the same withdraw legitimately afterwards.
    expect($change('leave')->status())->toBe(200)->and($state()[0])->toBe(0);
});

it('lets a school caller leave a visible platform club membership', function (): void {
    $school = clubsSchool();
    $student = clubsAccount();
    $tenant = app(TenantContext::class);
    [$club, $member] = $tenant->runFor(TenantKey::platform(), function () use ($student): array {
        $club = Club::factory()->create(['school_id' => null]);
        $member = ClubMember::factory()->create([
            'club_id' => $club->id, 'school_id' => null, 'student_id' => $student->id,
            'created_by' => $student->id, 'status' => 'pending', 'joined_at' => null,
        ]);

        return [$club, $member];
    });

    $response = clubMembershipWire('club-membership/change', 'club_membership.change', $school->id,
        ['club_id' => $club->id, 'student_id' => $student->id, 'action' => 'leave']);
    expect($response->status())->toBe(200, (string) $response->getContent())
        ->and($response->json('data.result.revision'))->toBe(1)
        ->and($tenant->runFor(TenantKey::platform(), fn (): string => $member->fresh()->status->value))->toBe('left');
});
