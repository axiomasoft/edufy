<?php

declare(strict_types=1);

use AiCore\Domain\Models\KnowledgeMapEntry;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Invoice;
use Contingent\Application\Ports\Notifications\NotificationChannel;
use Contingent\Contracts\EnrollmentService;
use Contingent\Contracts\TransferProcess;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use Database\Seeders\DatabaseSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Model;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\GiaAdmission;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use Tests\Support\EnrollmentOrderFixture;
use Tests\Support\Scenarios\TransferWorld;
use Tests\TestCase;

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->seed(DatabaseSeeder::class);

    User::created(function (User $user): void {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create([
                'user_id' => $user->id,
                'category' => 'enrollment',
                'channel' => $channel,
                'is_enabled' => $channel === NotificationChannel::InApp,
            ]);
        }
    });
});

/** @return array<string, mixed> */
function pilotRow(Model $model): array
{
    return $model->getRawOriginal();
}

/** @return array<string, mixed> */
function pilotStoredRow(Model $model): array
{
    $row = $model->newQuery()->whereKey($model->getKey())->firstOrFail();

    return pilotRow($row);
}

function pilotPendingTransfer(TransferWorld $world, ?string $exitOrderId = null): string
{
    return $world->school('A')->run(function () use ($exitOrderId, $world): string {
        $process = app(TransferProcess::class);
        $transferId = $process->initiate(
            payload: [
                'student_id' => $world->student->id,
                'from_school_id' => $world->schoolIds['A'],
                'to_school_id' => $world->schoolIds['B'],
            ],
            actorId: $world->actorIds['A'],
        );
        $process->fire(
            edge: 'transfer.submit',
            transferId: $transferId,
            payload: [],
            actorId: $world->actorIds['A'],
        );
        $process->fire(
            edge: 'transfer.donor_release',
            transferId: $transferId,
            payload: EnrollmentOrderFixture::payload(array_filter([
                'agreed_exit_date' => '2026-09-15',
                'exit_order_id' => $exitOrderId,
            ]), edge: 'transfer.donor_release', subjectId: $transferId),
            actorId: $world->actorIds['A'],
        );

        return $transferId;
    });
}

it('SC-ENROLL-001 activates a real B enrollment while preserving parallel A and C memberships', function (): void {
    $world = TransferWorld::withSchools('A', 'B', 'C');

    $result = $world->school('B')->run(fn () => app(EnrollmentService::class)->activate(
        studentId: $world->student->id,
        schoolId: $world->schoolIds['B'],
        educationForm: 'full_time',
        enrolledAt: '2026-09-15',
        actorId: $world->actorIds['B'],
        classId: $world->school('B')->class->id,
        entryOrderId: EnrollmentOrder::factory()->create(['school_id' => $world->schoolIds['B']])->id,
    ));

    expect($result->schoolId)->toBe($world->schoolIds['B'])
        ->and($result->entryBasis)->toBe('initial')
        ->and($result->classEnrollmentId)->not->toBeNull();

    foreach (['A', 'B', 'C'] as $school) {
        $world->school($school)->run(function () use ($school, $world): void {
            expect(SchoolEnrollment::query()
                ->where('student_id', $world->student->id)
                ->where('school_id', $world->schoolIds[$school])
                ->whereIn('status', ['active', 'academic_leave'])
                ->count())->toBe(1);
        });
    }

    $world->school('B')->run(function () use ($world): void {
        expect(AuditLog::query()->where('action', 'enrollment.activate')->count())->toBe(1)
            ->and(DomainEventOutbox::query()->where('name', 'contingent.enrollment.activated')->count())->toBe(1)
            ->and(StudentTransfer::query()->where('student_id', $world->student->id)->count())->toBe(0);
    });
});

it('SC-TRANSFER-001 002 003 and 013 preserve C, A history, person data and B2C data through completion', function (): void {
    $world = TransferWorld::withSchools('A', 'B', 'C');
    $discipline = Discipline::factory()->create(['code' => 'PILOT-HISTORY']);

    $history = $world->school('A')->run(function () use ($discipline, $world): array {
        $order = EnrollmentOrder::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'order_no' => 'PILOT-A-1',
            'order_type' => 'expulsion_by_transfer',
            'signed_by' => $world->actorIds['A'],
        ]);
        $consent = Consent::factory()->create([
            'parent_id' => $world->actorIds['A'],
            'student_id' => $world->student->id,
            'school_id' => $world->schoolIds['A'],
            'type' => 'pd_processing',
            'policy_version' => 'pilot-v1',
        ]);
        $subject = ClassSubject::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'class_id' => $world->school('A')->class->id,
            'group_id' => null,
            'discipline_id' => $discipline->id,
        ]);
        $debt = AcademicDebt::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'student_id' => $world->student->id,
            'class_subject_id' => $subject->id,
            'academic_year_id' => $world->school('A')->academicYear->id,
            'created_by' => $world->actorIds['A'],
        ]);
        $gia = GiaAdmission::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'student_id' => $world->student->id,
            'academic_year_id' => $world->school('A')->academicYear->id,
        ]);
        $document = EducationDocument::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'student_id' => $world->student->id,
            'academic_year_id' => $world->school('A')->academicYear->id,
            'issued_by' => $world->actorIds['A'],
            'registry_no' => 230923,
            'blank_number' => 'PILOT230923',
        ]);
        $absence = AbsenceEpisode::factory()->create([
            'school_id' => $world->schoolIds['A'],
            'student_id' => $world->student->id,
            'declared_by' => $world->actorIds['A'],
            'starts_on' => '2026-09-01',
            'ends_on' => '2026-09-10',
        ]);

        return [
            'exit_order_id' => $order->id,
            'rows' => [
                'order' => pilotStoredRow($order),
                'consent' => pilotStoredRow($consent),
                'debt' => pilotStoredRow($debt),
                'gia' => pilotStoredRow($gia),
                'document' => pilotStoredRow($document),
                'absence' => pilotStoredRow($absence),
            ],
            'ids' => [
                'order' => $order->id,
                'consent' => $consent->id,
                'debt' => $debt->id,
                'gia' => $gia->id,
                'document' => $document->id,
                'absence' => $absence->id,
            ],
        ];
    });

    $personRows = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($discipline, $world): array {
        $knowledge = KnowledgeMapEntry::factory()->create([
            'student_id' => $world->student->id,
            'discipline_id' => $discipline->id,
            'topic' => 'pilot-transfer-history',
            'mastery' => 0.75,
        ]);
        $credits = CreditAccount::factory()->create([
            'holder_type' => $world->student->getMorphClass(),
            'holder_id' => $world->student->id,
            'balance' => '125.0000',
        ]);
        $invoices = [];
        foreach (['A', 'B', 'C'] as $school) {
            $invoice = Invoice::factory()->create([
                'customer_type' => $world->school($school)->school->getMorphClass(),
                'customer_id' => $world->schoolIds[$school],
                'number' => 'PILOT-'.$school,
            ]);
            $invoices[$invoice->id] = pilotStoredRow($invoice);
        }

        return [
            'knowledge_id' => $knowledge->id,
            'knowledge' => pilotStoredRow($knowledge),
            'credit_id' => $credits->id,
            'credit' => pilotStoredRow($credits),
            'invoices' => $invoices,
        ];
    });

    $cBefore = $world->school('C')->run(fn (): array => [
        'school' => pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['C'])),
        'class' => pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['C'])),
    ]);
    $transferId = pilotPendingTransfer($world, $history['exit_order_id']);

    $world->school('B')->run(function () use ($transferId, $world): void {
        $process = app(TransferProcess::class);
        $process->fire('transfer.accept', $transferId, EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $transferId), $world->actorIds['B']);
        $transfer = StudentTransfer::query()->findOrFail($transferId);

        expect(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->entry_basis->value)->toBe('transfer_in')
            ->and(StudentEnrollment::query()->where('student_id', $world->student->id)->count())->toBe(0);

        $process->fire('transfer.complete', $transferId, [], $world->actorIds['B']);

        expect(StudentTransfer::query()->findOrFail($transferId)->status->value)->toBe('completed')
            ->and(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)->status->value)->toBe('active')
            ->and(Consent::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(AcademicDebt::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(GiaAdmission::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(EducationDocument::query()->where('student_id', $world->student->id)->count())->toBe(0);
    });

    $world->school('A')->run(function () use ($history, $world): void {
        expect(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['A'])->status->value)->toBe('left')
            ->and(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['A'])->left_reason?->value)->toBe('school_transfer')
            ->and(pilotRow(EnrollmentOrder::query()->findOrFail($history['ids']['order'])))->toBe($history['rows']['order'])
            ->and(pilotRow(Consent::query()->findOrFail($history['ids']['consent'])))->toBe($history['rows']['consent'])
            ->and(pilotRow(AcademicDebt::query()->findOrFail($history['ids']['debt'])))->toBe($history['rows']['debt'])
            ->and(pilotRow(GiaAdmission::query()->findOrFail($history['ids']['gia'])))->toBe($history['rows']['gia'])
            ->and(pilotRow(EducationDocument::query()->findOrFail($history['ids']['document'])))->toBe($history['rows']['document'])
            ->and(pilotRow(AbsenceEpisode::query()->findOrFail($history['ids']['absence'])))->toBe($history['rows']['absence']);
    });

    $world->school('C')->run(function () use ($cBefore, $world): void {
        expect([
            'school' => pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['C'])),
            'class' => pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['C'])),
        ])->toBe($cBefore);
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($personRows): void {
        expect(pilotRow(KnowledgeMapEntry::query()->findOrFail($personRows['knowledge_id'])))->toBe($personRows['knowledge'])
            ->and(pilotRow(CreditAccount::query()->findOrFail($personRows['credit_id'])))->toBe($personRows['credit']);
        foreach ($personRows['invoices'] as $id => $row) {
            expect(pilotRow(Invoice::query()->findOrFail($id)))->toBe($row);
        }
    });
});

it('SC-TRANSFER-004 cancels only B after accept and a terminal retry preserves A B and C', function (): void {
    $world = TransferWorld::withSchools('C', 'A', 'B');
    $transferId = pilotPendingTransfer($world);
    $cBefore = $world->school('C')->run(fn (): array => [
        pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['C'])),
        pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['C'])),
    ]);

    $world->school('B')->run(function () use ($transferId, $world): void {
        $process = app(TransferProcess::class);
        $process->fire('transfer.accept', $transferId, EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $transferId), $world->actorIds['B']);
        $transfer = StudentTransfer::query()->findOrFail($transferId);
        $classB = StudentEnrollment::factory()->create([
            'student_id' => $world->student->id,
            'school_id' => $world->schoolIds['B'],
            'class_id' => $world->school('B')->class->id,
            'enrolled_at' => '2026-09-15',
        ]);
        $process->fire('transfer.cancel', $transferId, EnrollmentOrderFixture::payload(['left_at' => '2026-09-16'], edge: 'transfer.cancel', subjectId: $transferId), $world->actorIds['A']);

        $beforeRetry = [
            'transfer' => pilotRow(StudentTransfer::query()->findOrFail($transferId)),
            'school' => pilotRow(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)),
            'class' => pilotRow(StudentEnrollment::query()->findOrFail($classB->id)),
            'notifications' => Notification::query()->count(),
            'outbox' => DomainEventOutbox::query()->count(),
        ];

        expect(fn () => $process->fire('transfer.cancel', $transferId, EnrollmentOrderFixture::payload(['left_at' => '2026-09-17'], edge: 'transfer.cancel', subjectId: $transferId), $world->actorIds['A']))->toThrow(LogicException::class);
        expect(pilotRow(StudentTransfer::query()->findOrFail($transferId)))->toBe($beforeRetry['transfer'])
            ->and(pilotRow(SchoolEnrollment::query()->findOrFail($transfer->to_enrollment_id)))->toBe($beforeRetry['school'])
            ->and(pilotRow(StudentEnrollment::query()->findOrFail($classB->id)))->toBe($beforeRetry['class'])
            ->and(Notification::query()->count())->toBe($beforeRetry['notifications'])
            ->and(DomainEventOutbox::query()->count())->toBe($beforeRetry['outbox']);
    });

    $world->school('A')->run(fn () => expect(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['A'])->status->value)->toBe('active'));
    $world->school('C')->run(fn () => expect([
        pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['C'])),
        pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['C'])),
    ])->toBe($cBefore));
});

it('SC-TRANSFER-006 allows independent A to B and C to B coordinators', function (): void {
    $world = TransferWorld::withSchools('B', 'C', 'A');
    $firstId = pilotPendingTransfer($world);

    $secondId = $world->school('C')->run(fn (): string => app(TransferProcess::class)->initiate(
        payload: [
            'student_id' => $world->student->id,
            'from_school_id' => $world->schoolIds['C'],
            'to_school_id' => $world->schoolIds['B'],
        ],
        actorId: $world->actorIds['C'],
    ));

    expect($secondId)->not->toBe($firstId);
    $world->school('B')->run(function () use ($firstId, $secondId): void {
        expect(StudentTransfer::query()->findOrFail($firstId)->status->value)->toBe('pending_recipient')
            ->and(StudentTransfer::query()->findOrFail($secondId)->status->value)->toBe('draft')
            ->and(StudentTransfer::query()->whereIn('id', [$firstId, $secondId])->count())->toBe(2);
    });
});

it('SC-TRANSFER-011 denies school C acceptance without changing A B or C', function (): void {
    $world = TransferWorld::withSchools('A', 'C', 'B');
    $transferId = pilotPendingTransfer($world);
    $aBefore = $world->school('A')->run(fn (): array => [
        pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['A'])),
        pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['A'])),
    ]);
    $cBefore = $world->school('C')->run(fn (): array => [
        pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['C'])),
        pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['C'])),
    ]);

    $world->school('B')->run(function () use ($transferId, $world): void {
        $notifications = Notification::query()->count();
        $outbox = DomainEventOutbox::query()->count();

        expect(fn () => app(TransferProcess::class)->fire(
            edge: 'transfer.accept',
            transferId: $transferId,
            payload: EnrollmentOrderFixture::payload([], edge: 'transfer.accept', subjectId: $transferId),
            actorId: $world->actorIds['C'],
        ))->toThrow(LogicException::class);

        expect(StudentTransfer::query()->findOrFail($transferId)->status->value)->toBe('pending_recipient')
            ->and(SchoolEnrollment::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(Notification::query()->count())->toBe($notifications)
            ->and(DomainEventOutbox::query()->count())->toBe($outbox)
            ->and(AuditLog::query()->where('action', 'transfer.accept.denied')->count())->toBe(1);
    });

    $world->school('A')->run(fn () => expect([
        pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['A'])),
        pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['A'])),
    ])->toBe($aBefore));
    $world->school('C')->run(fn () => expect([
        pilotRow(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds['C'])),
        pilotRow(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds['C'])),
    ])->toBe($cBefore));
});
