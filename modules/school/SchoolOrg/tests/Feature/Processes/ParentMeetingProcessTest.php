<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Processes;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\Processes\ParentMeetingProcessService;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;
use SchoolOrg\Contracts\SchoolProcessNotificationPort;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;
use SchoolOrg\Domain\Enums\EventParticipantStatus;
use SchoolOrg\Domain\Enums\SchoolEventKind;
use SchoolOrg\Domain\Enums\SchoolEventStatus;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Tests\Support\CanonicalAccount;
use SchoolOrg\Tests\Support\SyntheticSchoolProcessWitness;

final class ParentMeetingProcessTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string CLASS_A = '01960000-0000-7000-8000-000000000902';

    private const string HOMEROOM_A = '01960000-0000-7000-8000-000000000903';

    private const string REVIEWER_B = '01960000-0000-7000-8000-000000000904';

    private const string DIRECTOR_C = '01960000-0000-7000-8000-000000000905';

    private const string STUDENT_ACTIVE = '01960000-0000-7000-8000-000000000906';

    private const string STUDENT_TRANSFERRED = '01960000-0000-7000-8000-000000000907';

    #[Test]
    public function binds_existing_school_event_filters_revoked_guardians_before_invite_and_separates_event_rsvp_from_protocol(): void
    {
        $type = SchoolType::factory()->create();
        $network = SchoolNetwork::factory()->create();
        $school = School::factory()->create(['type_id' => $type->id, 'network_id' => $network->id]);
        $schoolId = (string) $school->id;

        $organizer = CanonicalAccount::factory()->create();
        $guardianActive = CanonicalAccount::factory()->create();
        $guardianRevoked = CanonicalAccount::factory()->create();
        $guardianTransferred = CanonicalAccount::factory()->create();

        /** @var SchoolEvent $event */
        $event = $this->app->make(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $organizer): SchoolEvent {
            return SchoolEvent::factory()->create([
                'school_id' => $schoolId,
                'organizer_id' => $organizer->id,
                'event_kind' => SchoolEventKind::ParentMeeting,
                'status' => SchoolEventStatus::Planned,
            ]);
        });

        $witness = new SyntheticSchoolProcessWitness;
        $witness->grantProcessActor(self::HOMEROOM_A, $schoolId, 'parent_meeting', ['bind_event', 'invite']);
        $witness->grantProcessActor(self::DIRECTOR_C, $schoolId, 'parent_meeting', ['approve_protocol']);
        $witness->setRecipientVisibility((string) $guardianActive->id, self::STUDENT_ACTIVE, $schoolId, true, true);
        $witness->setRecipientVisibility((string) $guardianRevoked->id, self::STUDENT_ACTIVE, $schoolId, false, false, 'guardian_revoked');
        $witness->setRecipientVisibility((string) $guardianTransferred->id, self::STUDENT_TRANSFERRED, $schoolId, true, true);

        $this->app->instance(SchoolProcessAuthorityPort::class, $witness);
        $this->app->instance(SchoolProcessPolicyPort::class, $witness);
        $this->app->instance(SchoolProcessNotificationPort::class, $witness);

        $service = $this->app->make(ParentMeetingProcessService::class);
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');

        // Rejects individual student grades in class meeting agenda
        try {
            $service->bindMeetingProcessToEvent(
                operationId: 'op-pm-bad',
                actorId: self::HOMEROOM_A,
                schoolId: $schoolId,
                classId: self::CLASS_A,
                schoolEventId: (string) $event->id,
                templateKey: 'parent_meeting.standard',
                templateVersion: 1,
                reviewerId: self::REVIEWER_B,
                approverId: self::DIRECTOR_C,
                agendaPayload: ['individual_student_grades' => ['5', '2']],
                sourceBindings: ['school_event_id' => $event->id],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('forbidden_individual_student_data_in_class_meeting:individual_student_grades', $e->reason);
        }

        // Binds to existing SchoolEvent without creating a duplicate SchoolEvent row
        $process = $service->bindMeetingProcessToEvent(
            operationId: 'op-pm-bind',
            actorId: self::HOMEROOM_A,
            schoolId: $schoolId,
            classId: self::CLASS_A,
            schoolEventId: (string) $event->id,
            templateKey: 'parent_meeting.standard',
            templateVersion: 1,
            reviewerId: self::REVIEWER_B,
            approverId: self::DIRECTOR_C,
            agendaPayload: ['topics' => ['Term overview', 'Excursion schedule']],
            sourceBindings: ['school_event_id' => $event->id],
        );

        $dispatchResult = $service->dispatchMeetingInvitations(
            actorId: self::HOMEROOM_A,
            schoolId: $schoolId,
            processId: $process->id,
            operationId: 'op-pm-invite',
            candidateGuardians: [
                ['guardian_id' => (string) $guardianActive->id, 'student_id' => self::STUDENT_ACTIVE],
                ['guardian_id' => (string) $guardianRevoked->id, 'student_id' => self::STUDENT_ACTIVE],
                ['guardian_id' => (string) $guardianTransferred->id, 'student_id' => self::STUDENT_TRANSFERRED],
            ],
            currentActiveClassStudentIds: [self::STUDENT_ACTIVE],
            now: $now,
        );

        self::assertSame([(string) $guardianActive->id], $dispatchResult['invited_guardians']);
        self::assertCount(2, $dispatchResult['excluded_guardians']);
        self::assertCount(1, $witness->sentNotifications);

        // Verify SchoolEvent count is still 1, participant status is Invited (not Confirmed/Present), and Held status does not auto-approve protocol
        $this->app->make(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($event, $guardianActive, $process): void {
            self::assertSame(1, SchoolEvent::query()->count());
            $participant = SchoolEventParticipant::query()->where('event_id', $event->id)->where('user_id', $guardianActive->id)->firstOrFail();
            self::assertSame(EventParticipantStatus::Invited, $participant->status);

            $event->status = SchoolEventStatus::Held;
            $event->save();
            self::assertSame('draft', $process->fresh()?->status);
        });

        $approvedProtocol = $service->approveMeetingProtocol(
            approverActorId: self::DIRECTOR_C,
            schoolId: $schoolId,
            processId: $process->id,
            expectedRevision: 1,
            expectedContentSha256: $process->content_sha256,
            operationId: 'op-pm-approve-protocol',
        );
        self::assertSame('approved', $approvedProtocol->status);
    }
}
