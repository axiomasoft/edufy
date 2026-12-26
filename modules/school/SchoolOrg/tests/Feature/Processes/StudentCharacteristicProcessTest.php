<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Processes;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\Processes\StudentCharacteristicProcessService;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;
use SchoolOrg\Tests\Support\SyntheticSchoolProcessWitness;

final class StudentCharacteristicProcessTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000000801';

    private const string CLASS_A = '01960000-0000-7000-8000-000000000802';

    private const string STUDENT_1 = '01960000-0000-7000-8000-000000000803';

    private const string STUDENT_2 = '01960000-0000-7000-8000-000000000804';

    private const string HOMEROOM_A = '01960000-0000-7000-8000-000000000805';

    private const string ARBITRARY_TEACHER = '01960000-0000-7000-8000-000000000806';

    private const string REVIEWER_B = '01960000-0000-7000-8000-000000000807';

    private const string DIRECTOR_C = '01960000-0000-7000-8000-000000000808';

    private const string GUARDIAN_1 = '01960000-0000-7000-8000-000000000809';

    #[Test]
    public function enforces_student_scope_forbids_medical_or_transcript_leaks_and_gates_recipient_disclosure(): void
    {
        $witness = new SyntheticSchoolProcessWitness;
        $witness->grantProcessActor(self::HOMEROOM_A, self::SCHOOL_A, 'student_characteristic', ['create']);
        $witness->grantProcessActor(self::REVIEWER_B, self::SCHOOL_A, 'student_characteristic', ['review']);
        $witness->grantProcessActor(self::DIRECTOR_C, self::SCHOOL_A, 'student_characteristic', ['approve', 'withdraw']);
        $this->app->instance(SchoolProcessAuthorityPort::class, $witness);
        $this->app->instance(SchoolProcessPolicyPort::class, $witness);

        $service = $this->app->make(StudentCharacteristicProcessService::class);

        // Arbitrary teacher without assignment cannot initiate characteristic
        try {
            $service->createCharacteristicDraft(
                operationId: 'op-char-unauth',
                actorId: self::ARBITRARY_TEACHER,
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                studentId: self::STUDENT_1,
                templateKey: 'characteristic.standard',
                templateVersion: 1,
                purpose: 'school.characteristic.internal',
                audienceScope: ['audience' => 'internal'],
                reviewerId: self::REVIEWER_B,
                approverId: self::DIRECTOR_C,
                sourceBindings: ['student_id' => self::STUDENT_1],
                contentPayload: ['student_id' => self::STUDENT_1, 'author_assertions' => ['diligent']],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertStringContainsString('process_action_denied', $e->reason);
        }

        // Student subject mismatch is rejected
        try {
            $service->createCharacteristicDraft(
                operationId: 'op-char-mismatch',
                actorId: self::HOMEROOM_A,
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                studentId: self::STUDENT_1,
                templateKey: 'characteristic.standard',
                templateVersion: 1,
                purpose: 'school.characteristic.internal',
                audienceScope: ['audience' => 'internal'],
                reviewerId: self::REVIEWER_B,
                approverId: self::DIRECTOR_C,
                sourceBindings: ['student_id' => self::STUDENT_2],
                contentPayload: ['student_id' => self::STUDENT_1],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('student_characteristic_subject_mismatch', $e->reason);
        }

        // Medical diagnosis or raw AI transcript is rejected
        try {
            $service->createCharacteristicDraft(
                operationId: 'op-char-med',
                actorId: self::HOMEROOM_A,
                schoolId: self::SCHOOL_A,
                classId: self::CLASS_A,
                studentId: self::STUDENT_1,
                templateKey: 'characteristic.standard',
                templateVersion: 1,
                purpose: 'school.characteristic.internal',
                audienceScope: ['audience' => 'internal'],
                reviewerId: self::REVIEWER_B,
                approverId: self::DIRECTOR_C,
                sourceBindings: ['student_id' => self::STUDENT_1],
                contentPayload: ['student_id' => self::STUDENT_1, 'medical_diagnosis' => 'ICD-10'],
            );
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('forbidden_characteristic_field:medical_diagnosis', $e->reason);
        }

        // Valid draft -> review -> approval
        $draft = $service->createCharacteristicDraft(
            operationId: 'op-char-ok',
            actorId: self::HOMEROOM_A,
            schoolId: self::SCHOOL_A,
            classId: self::CLASS_A,
            studentId: self::STUDENT_1,
            templateKey: 'characteristic.standard',
            templateVersion: 1,
            purpose: 'school.characteristic.guardian_view',
            audienceScope: ['audience' => 'guardian'],
            reviewerId: self::REVIEWER_B,
            approverId: self::DIRECTOR_C,
            sourceBindings: ['student_id' => self::STUDENT_1],
            contentPayload: ['student_id' => self::STUDENT_1, 'author_assertions' => ['attentive']],
        );

        $service->reviewCharacteristic(self::REVIEWER_B, self::SCHOOL_A, $draft->id, 1, $draft->content_sha256, 'accepted');
        $approved = $service->approveCharacteristic(self::DIRECTOR_C, self::SCHOOL_A, $draft->id, 1, $draft->content_sha256, 'op-char-app');
        self::assertSame('approved', $approved->status);

        // Guardian without verified personal_data consent / visibility is denied
        $witness->setRecipientVisibility(self::GUARDIAN_1, self::STUDENT_1, self::SCHOOL_A, true, false, 'personal_data_consent_missing');
        try {
            $service->readForRecipient(self::GUARDIAN_1, self::SCHOOL_A, $approved->id);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('personal_data_consent_missing', $e->reason);
        }

        // Once verified, guardian can read approved characteristic
        $witness->setRecipientVisibility(self::GUARDIAN_1, self::STUDENT_1, self::SCHOOL_A, true, true);
        $disclosed = $service->readForRecipient(self::GUARDIAN_1, self::SCHOOL_A, $approved->id);
        self::assertSame($approved->id, $disclosed->id);

        // Withdrawal immediately blocks new disclosure while keeping audit/process record
        $service->withdrawCharacteristic(self::DIRECTOR_C, self::SCHOOL_A, $approved->id, 'Superseded', 'op-char-withdraw');
        try {
            $service->readForRecipient(self::GUARDIAN_1, self::SCHOOL_A, $approved->id);
            self::fail('Expected InvalidAttendanceReport.');
        } catch (InvalidAttendanceReport $e) {
            self::assertSame('characteristic_not_approved_or_withdrawn', $e->reason);
        }
    }
}
