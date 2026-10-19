<?php

declare(strict_types=1);

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once dirname(__DIR__, 2).'/Support/functions.php';

/** Academy producer boundary: academy.club_leadership.can_lead and academy.club_membership_reader.* for the community gate. */
const CLUB_READER_BEARER = 'academy-club-reader-bearer-0000001';

beforeEach(function (): void {
    clubsOwnerWorld($this);
    config()->set('academy.wire.credentials', [['caller' => 'community', 'sha256' => hash('sha256', CLUB_READER_BEARER), 'testing' => true,
        'operations' => ['academy.club_leadership.can_lead', 'academy.club_membership_reader.is_active_member', 'academy.club_membership_reader.belongs_to_school']]]);
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

afterEach(function (): void {
    clubsOwnerRestore();
});

function clubReaderWire(string $path, string $purpose, string $type, ?string $scope, array $payload): TestResponse
{
    return test()->withToken(CLUB_READER_BEARER)->postJson('/internal/v1/'.$path, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $type, 'owner' => 'academy', 'id' => $scope, 'purpose' => $purpose],
        'reason' => null, 'payload' => $payload, 'expected_revision' => null,
    ]);
}

it('answers club membership and leadership facts in the scoped school only', function (): void {
    $school = clubsSchool();
    $other = clubsSchool();
    $student = clubsAccount();
    $creator = clubsAccount();
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id, 'school_id' => $school->id, 'student_id' => $student->id, 'created_by' => $creator->id, 'status' => 'active', 'joined_at' => now(),
    ]));

    $member = clubReaderWire('club-membership-reader/is-active-member', 'club_membership_reader.is_active_member', 'school', $school->id, ['student_id' => $student->id, 'club_id' => $club->id]);
    expect($member->status())->toBe(200, (string) $member->getContent())->and($member->json('data.result'))->toBeTrue();
    expect(clubReaderWire('club-membership-reader/is-active-member', 'club_membership_reader.is_active_member', 'school', $other->id, ['student_id' => $student->id, 'club_id' => $club->id])->json('data.result'))->toBeFalse();

    $belongs = clubReaderWire('club-membership-reader/belongs-to-school', 'club_membership_reader.belongs_to_school', 'school', $school->id, ['club_id' => $club->id, 'school_id' => $school->id]);
    expect($belongs->json('data.result'))->toBeTrue()
        ->and(clubReaderWire('club-membership-reader/belongs-to-school', 'club_membership_reader.belongs_to_school', 'school', $other->id, ['club_id' => $club->id, 'school_id' => $school->id])->status())->toBe(403);

    $lead = clubReaderWire('club-leadership/can-lead', 'club_leadership.can_lead', 'school', $school->id, ['user_id' => $creator->id, 'club_id' => $club->id]);
    expect($lead->status())->toBe(200, (string) $lead->getContent())->and($lead->json('data.result'))->toBeFalse();
});

it('refuses platform scope and malformed ids', function (): void {
    $club = (string) Str::uuid7();
    expect(clubReaderWire('club-leadership/can-lead', 'club_leadership.can_lead', 'platform', null, ['user_id' => (string) Str::uuid7(), 'club_id' => $club])->status())->toBe(403)
        ->and(clubReaderWire('club-leadership/can-lead', 'club_leadership.can_lead', 'school', clubsSchool()->id, ['user_id' => 'x', 'club_id' => $club])->status())->toBe(422);
});
