<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use Messenger\Application\Gate\GateConnectionContext;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Application\Gate\MessengerGateException;
use Messenger\Application\Policies\ConnectionPolicyResolver;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\GateDenyCode;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Models\MessagePolicy;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

describe('MessengerGate authorization', function (): void {
    it('denies stranger-child mutations before any driver side effect', function (string $operation): void {
        messengerSeedPolicies();
        $fixture = messengerClassFixture(enrollStudent: true, teacherTeaches: false);
        messengerMockStudentAge(isMinor: true);
        $driver = Mockery::mock(MessengerPort::class);
        $driver->shouldNotReceive('createChannel', 'direct', 'addMember');
        app()->instance(MessengerPort::class, $driver);
        app()->forgetInstance(MessengerGate::class);
        messengerRunForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture, $operation): void {
            $context = new GateConnectionContext(
                actorUserId: $fixture['teacher']->id, actorRole: 'teacher',
                targetUserId: $fixture['student']->id, targetRole: 'student',
                schoolId: $fixture['school']->id, classId: $fixture['class']->id,
            );
            $gate = app(MessengerGate::class);
            try {
                match ($operation) {
                    'createChannel' => $gate->createChannel(actorContext: $context, kind: ChannelKind::Direct, memberUserIds: [$fixture['teacher']->id, $fixture['student']->id]),
                    'direct' => $gate->direct(context: $context, peerUserId: $fixture['student']->id, peerRole: 'student'),
                    'addMember' => $gate->addMember(context: $context, channelRef: new MessengerChannelRef(ref: (string) Str::uuid7())),
                };
                test()->fail('Forbidden driver mutation was reached.');
            } catch (MessengerGateException $exception) {
                expect($exception->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
            }
        });
    })->with(['createChannel', 'direct', 'addMember']);

    it('denies at least twelve role pairs without a policy row using policy_missing', function (): void {
        messengerSeedPolicies();

        $pairs = [
            ['club_leader', 'methodist'],
            ['marketplace_author', 'teacher'],
            ['ministry_staff', 'admin'],
            ['student', 'club_leader'],
            ['teacher', 'club_leader'],
            ['parent', 'club_leader'],
            ['ai_agent', 'club_leader'],
            ['platform_admin', 'club_leader'],
            ['club_leader', 'methodist'],
            ['marketplace_author', 'admin'],
            ['ministry_staff', 'director'],
            ['student', 'marketplace_author'],
        ];

        messengerRunPlatform(function () use ($pairs): void {
            $resolver = app(ConnectionPolicyResolver::class);

            foreach ($pairs as [$actorRole, $targetRole]) {
                $decision = $resolver->resolve(schoolId: null, actorRole: $actorRole, targetRole: $targetRole);

                expect($decision->allowed)->toBeFalse()
                    ->and($decision->denyCode)->toBe(GateDenyCode::PolicyMissing);
            }
        });
    });

    it('denies adult to stranger child DM even when school policy is softer', function (): void {
        messengerSeedPolicies();
        $school = School::factory()->create();

        messengerRunForSchool(schoolId: $school->id, operation: function () use ($school): void {
            MessagePolicy::query()->create([
                'school_id' => $school->id,
                'actor_role' => 'teacher',
                'target_role' => 'student',
                'permission' => 'allowed',
                'min_target_age' => null,
            ]);
        });

        $teacher = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(10)->toDateString()]);

        messengerMockStudentAge(isMinor: true);

        $decision = messengerRunForSchool(schoolId: $school->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $teacher->id,
            actorRole: 'teacher',
            targetUserId: $student->id,
            targetRole: 'student',
            schoolId: $school->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
    });

    it('applies min_target_age to the target birth date', function (): void {
        messengerSeedPolicies();

        $teacher = User::factory()->create(['birth_date' => now()->subYears(40)->toDateString()]);
        $student = User::factory()->create(['birth_date' => now()->subYears(12)->toDateString()]);

        messengerMockStudentAge(isMinor: true);

        $decision = messengerRunPlatform(fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $teacher->id,
            actorRole: 'teacher',
            targetUserId: $student->id,
            targetRole: 'student',
            schoolId: null,
            classId: (string) Str::uuid7(),
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AgeGateTarget);
    });

    it('denies parent addMember without a confirmed parent link', function (): void {
        messengerSeedPolicies();

        $student = User::factory()->create();
        $parent = User::factory()->create();
        $teacher = User::factory()->create();

        $decision = messengerRunPlatform(fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $teacher->id,
            actorRole: 'teacher',
            targetUserId: $parent->id,
            targetRole: 'parent',
            schoolId: null,
            relatedStudentId: $student->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::ParentLinkUnconfirmed);
    });

    it('allows club_leader to student only with approved vetting, club school and target membership', function (): void {
        messengerSeedPolicies();

        $deniedLeadership = messengerClubFixture(member: true);
        messengerMockStudentAge(isMinor: true);
        messengerMockClubLeadership(canLead: false);

        $denied = messengerRunForSchool(schoolId: $deniedLeadership['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $deniedLeadership['leader']->id,
            actorRole: 'club_leader',
            targetUserId: $deniedLeadership['student']->id,
            targetRole: 'student',
            schoolId: $deniedLeadership['school']->id,
            clubId: $deniedLeadership['club']->id,
        )));

        $outsider = messengerClubFixture(member: false);
        messengerMockStudentAge(isMinor: true);
        messengerMockClubLeadership(canLead: true);

        $deniedMembership = messengerRunForSchool(schoolId: $outsider['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $outsider['leader']->id,
            actorRole: 'club_leader',
            targetUserId: $outsider['student']->id,
            targetRole: 'student',
            schoolId: $outsider['school']->id,
            clubId: $outsider['club']->id,
        )));

        $linked = messengerClubFixture(member: true);
        messengerMockStudentAge(isMinor: true);
        messengerMockClubLeadership(canLead: true);

        $allowed = messengerRunForSchool(schoolId: $linked['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $linked['leader']->id,
            actorRole: 'club_leader',
            targetUserId: $linked['student']->id,
            targetRole: 'student',
            schoolId: $linked['school']->id,
            clubId: $linked['club']->id,
        )));

        expect($denied->allowed)->toBeFalse()
            ->and($denied->denyCode)->toBe(GateDenyCode::ClubLeadershipUnapproved)
            ->and($deniedMembership->allowed)->toBeFalse()
            ->and($deniedMembership->denyCode)->toBe(GateDenyCode::AdultStrangerChild)
            ->and($allowed->allowed)->toBeTrue();
    });

    it('denies teacher to a stranger child even with a valid foreign classId', function (): void {
        messengerSeedPolicies();
        $own = messengerClassFixture(enrollStudent: true, teacherTeaches: true);
        $foreign = messengerClassFixture(enrollStudent: true, teacherTeaches: true);
        messengerMockStudentAge(isMinor: true);

        $decision = messengerRunForSchool(schoolId: $own['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $own['teacher']->id,
            actorRole: 'teacher',
            targetUserId: $foreign['student']->id,
            targetRole: 'student',
            schoolId: $own['school']->id,
            classId: $foreign['class']->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
    });

    it('denies teacher to an enrolled student of another school even if schoolId is spoofed', function (): void {
        messengerSeedPolicies();
        $own = messengerClassFixture(enrollStudent: true, teacherTeaches: true);
        $other = messengerClassFixture(enrollStudent: true, teacherTeaches: true);
        messengerMockStudentAge(isMinor: true);

        $decision = messengerRunForSchool(schoolId: $other['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $own['teacher']->id,
            actorRole: 'teacher',
            targetUserId: $other['student']->id,
            targetRole: 'student',
            schoolId: $other['school']->id,
            classId: $other['class']->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
    });

    it('allows a teacher who teaches the class of the enrolled student', function (): void {
        messengerSeedPolicies();
        $fixture = messengerClassFixture(enrollStudent: true, teacherTeaches: true);
        messengerMockStudentAge(isMinor: true);

        $decision = messengerRunForSchool(schoolId: $fixture['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $fixture['teacher']->id,
            actorRole: 'teacher',
            targetUserId: $fixture['student']->id,
            targetRole: 'student',
            schoolId: $fixture['school']->id,
            classId: $fixture['class']->id,
        )));

        expect($decision->allowed)->toBeTrue();
    });

    it('allows a homeroom teacher of the class of the enrolled student', function (): void {
        messengerSeedPolicies();
        $fixture = messengerClassFixture(enrollStudent: true, teacherTeaches: false, homeroom: true);
        messengerMockStudentAge(isMinor: true);

        $decision = messengerRunForSchool(schoolId: $fixture['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $fixture['teacher']->id,
            actorRole: 'homeroom',
            targetUserId: $fixture['student']->id,
            targetRole: 'student',
            schoolId: $fixture['school']->id,
            classId: $fixture['class']->id,
        )));

        expect($decision->allowed)->toBeTrue();
    });

    it('denies a class teacher when the target student is not enrolled in that class', function (): void {
        messengerSeedPolicies();
        $fixture = messengerClassFixture(enrollStudent: false, teacherTeaches: true);
        messengerMockStudentAge(isMinor: true);

        $decision = messengerRunForSchool(schoolId: $fixture['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $fixture['teacher']->id,
            actorRole: 'teacher',
            targetUserId: $fixture['student']->id,
            targetRole: 'student',
            schoolId: $fixture['school']->id,
            classId: $fixture['class']->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
    });

    it('denies club_leader when the student belongs to a different club', function (): void {
        messengerSeedPolicies();
        $own = messengerClubFixture(member: true);
        $other = messengerClubFixture(member: true);
        messengerMockStudentAge(isMinor: true);
        messengerMockClubLeadership(canLead: true);

        $decision = messengerRunForSchool(schoolId: $own['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $own['leader']->id,
            actorRole: 'club_leader',
            targetUserId: $other['student']->id,
            targetRole: 'student',
            schoolId: $own['school']->id,
            clubId: $own['club']->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
    });

    it('denies adult to child when target age is unknown', function (): void {
        messengerSeedPolicies();
        $fixture = messengerClassFixture(enrollStudent: false, teacherTeaches: false);
        messengerMockStudentAge(isMinor: null);

        $decision = messengerRunForSchool(schoolId: $fixture['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $fixture['teacher']->id,
            actorRole: 'teacher',
            targetUserId: $fixture['student']->id,
            targetRole: 'student',
            schoolId: $fixture['school']->id,
            classId: $fixture['class']->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
    });

    it('denies when a class teaching lookup throws instead of allowing the connection', function (): void {
        messengerSeedPolicies();
        $fixture = messengerClassFixture(enrollStudent: true, teacherTeaches: true);
        messengerMockStudentAge(isMinor: true);

        app()->forgetInstance(MessengerGate::class);
        $teaching = Mockery::mock(ClassTeachingReader::class);
        $teaching->shouldReceive('teaches')->andThrow(new RuntimeException('class teaching lookup failed'));
        app()->instance(ClassTeachingReader::class, $teaching);

        $decision = messengerRunForSchool(schoolId: $fixture['school']->id, operation: fn () => app(MessengerGate::class)->authorizeConnection(context: new GateConnectionContext(
            actorUserId: $fixture['teacher']->id,
            actorRole: 'teacher',
            targetUserId: $fixture['student']->id,
            targetRole: 'student',
            schoolId: $fixture['school']->id,
            classId: $fixture['class']->id,
        )));

        expect($decision->allowed)->toBeFalse()
            ->and($decision->denyCode)->toBe(GateDenyCode::AdultStrangerChild);
    });
});
