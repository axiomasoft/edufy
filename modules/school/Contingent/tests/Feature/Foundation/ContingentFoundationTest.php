<?php

declare(strict_types=1);

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Enums\ClassTransferStatus;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Enums\ExpulsionStatus;
use Contingent\Domain\Enums\StaffVerificationStatus;
use Contingent\Domain\Fsm\MachineRegistry;
use Contingent\Domain\Models\ClassTransfer;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentExpulsion;
use Contingent\Domain\Models\StudentTransfer;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Notifications\Application\Routing\ResolveRecipients;
use Platform\Domain\Models\AuditLog;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\Support\EnrollmentFixture;

/** @return array{order:string,school:string,student:string,actor:string,class:SchoolClass,otherClass:SchoolClass,episode:SchoolEnrollment,classEpisode:StudentEnrollment,staff:SchoolStaff} */
function contingentFoundationFixture(): array
{
    $school = School::factory()->create()->id;
    $student = User::factory()->create()->id;
    $actor = User::factory()->create()->id;

    return app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $student, $actor): array {
        $order = EnrollmentOrder::factory()->create(['school_id' => $school])->id;
        $year = AcademicYear::factory()->create(['school_id' => $school]);
        $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id]);
        $otherClass = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id, 'name' => '7B']);
        $episode = SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $student, 'enrolled_at' => '2026-09-01']);
        $classEpisode = StudentEnrollment::factory()->create(['school_id' => $school, 'student_id' => $student, 'class_id' => $class->id, 'enrolled_at' => '2026-09-01']);
        $staff = SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $actor]);

        return compact('order', 'school', 'student', 'actor', 'class', 'otherClass', 'episode', 'classEpisode', 'staff');
    });
}

function contingentFoundationEdge(string $edge, Closure $action, ?Closure $guard = null, ?Closure $policy = null): string
{
    $machines = app(StateMachinePort::class);
    $type = 'foundation_'.bin2hex(random_bytes(8));
    $machines->registerCreation(subjectType: $type, edge: $edge, transitionFactory: fn () => new NamedCreationTransition(name: $edge, from: 'requested', to: 'resolved', guard: $guard ?? fn () => true, policy: $policy ?? fn () => true, action: $action));

    return $machines->create(edge: $edge, subjectType: $type, payload: []);
}

it('ContingentFoundation freezes three SQL status domains and rejects invalid statuses and transfer expulsion basis', function (): void {
    $f = contingentFoundationFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f): void {
        $rows = [
            [StudentExpulsion::class, ExpulsionStatus::class, ['student_id' => $f['student'], 'enrollment_id' => $f['episode']->id, 'initiated_by' => $f['actor'], 'basis_hint' => 'parent_decision', 'requested_at' => now()]],
            [ClassTransfer::class, ClassTransferStatus::class, ['student_id' => $f['student'], 'from_class_id' => $f['class']->id, 'to_class_id' => $f['otherClass']->id, 'initiated_by' => $f['actor'], 'requested_at' => now()]],
            [StaffVerification::class, StaffVerificationStatus::class, ['school_staff_id' => $f['staff']->id]],
        ];
        foreach ($rows as [$model, $enum, $attributes]) {
            $table = (new $model)->getTable();
            $record = DB::selectOne(query: 'SELECT pg_get_constraintdef(oid) AS domain FROM pg_constraint WHERE conname = ?', bindings: [$table.'_status_domain']);
            if (! is_object($record) || ! isset($record->domain) || ! is_string($record->domain)) {
                throw new LogicException('Missing SQL constraint.');
            }
            $check = $record->domain;
            preg_match_all("/'([^']+)'/", $check, $matches);
            expect($matches[1])->toEqualCanonicalizing(array_column($enum::cases(), 'value'));
            expect(fn () => DB::transaction(fn () => $model::query()->insert([...$attributes, 'id' => (string) Str::uuid(), 'school_id' => $f['school'], 'status' => 'outside_domain'])))->toThrow(QueryException::class);
        }
        $record = DB::selectOne(query: 'SELECT pg_get_constraintdef(oid) AS domain FROM pg_constraint WHERE conname = ?', bindings: ['idt_student_expulsions_basis_domain']);
        if (! is_object($record) || ! isset($record->domain) || ! is_string($record->domain)) {
            throw new LogicException('Missing SQL constraint.');
        }
        $check = $record->domain;
        preg_match_all("/'([^']+)'/", $check, $matches);
        expect($matches[1])->toEqualCanonicalizing(array_values(array_diff(array_column(EnrollmentExitBasis::cases(), 'value'), ['transfer'])));
        expect(fn () => DB::transaction(fn () => StudentExpulsion::query()->insert(['id' => (string) Str::uuid(), 'school_id' => $f['school'], 'student_id' => $f['student'], 'enrollment_id' => $f['episode']->id, 'initiated_by' => $f['actor'], 'requested_at' => now(), 'status' => 'requested', 'basis_hint' => 'transfer'])))->toThrow(QueryException::class);
    });
});

it('ContingentFoundation retains unique and exclusion constraints and verification active uniqueness', function (): void {
    $f = contingentFoundationFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f): void {
        $leave = EnrollmentLeave::factory()->create(['enrollment_id' => $f['episode']->id, 'created_by' => $f['actor'], 'starts_at' => '2026-09-02']);
        expect(fn () => DB::transaction(fn () => EnrollmentLeave::factory()->create(['enrollment_id' => $f['episode']->id, 'created_by' => $f['actor'], 'starts_at' => '2026-09-06'])))->toThrow(QueryException::class);
        EnrollmentFixture::run(fn () => EnrollmentLeave::query()->whereKey($leave->id)->update(['ended_at' => '2026-09-05']));
        expect(fn () => DB::transaction(fn () => EnrollmentLeave::factory()->create(['enrollment_id' => $f['episode']->id, 'created_by' => $f['actor'], 'starts_at' => '2026-09-04', 'ended_at' => '2026-09-06'])))->toThrow(QueryException::class);
        expect(EnrollmentLeave::factory()->create(['enrollment_id' => $f['episode']->id, 'created_by' => $f['actor'], 'starts_at' => '2026-09-05'])->id)->not->toBe($leave->id);
        StaffVerification::factory()->create(['school_id' => $f['school'], 'school_staff_id' => $f['staff']->id]);
        expect(fn () => DB::transaction(fn () => StaffVerification::factory()->create(['school_id' => $f['school'], 'school_staff_id' => $f['staff']->id, 'status' => 'in_review'])))->toThrow(QueryException::class);
        foreach (['approved', 'rejected', 'withdrawn'] as $status) {
            expect(StaffVerification::factory()->create(['school_id' => $f['school'], 'school_staff_id' => $f['staff']->id, 'status' => $status])->status->value)->toBe($status);
        }
    });
});

it('ContingentFoundation isolates all coordinator roots and exposes a transfer only to either endpoint', function (): void {
    $a = contingentFoundationFixture();
    $b = contingentFoundationFixture();
    $c = School::factory()->create()->id;
    $rows = [];
    foreach ([$a, $b] as $f) {
        $rows[$f['school']] = app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), fn () => [
            StudentExpulsion::factory()->create(['school_id' => $f['school'], 'student_id' => $f['student'], 'enrollment_id' => $f['episode']->id, 'initiated_by' => $f['actor']]),
            ClassTransfer::factory()->create(['school_id' => $f['school'], 'student_id' => $f['student'], 'from_class_id' => $f['class']->id, 'to_class_id' => $f['otherClass']->id, 'initiated_by' => $f['actor']]),
            StaffVerification::factory()->create(['school_id' => $f['school'], 'school_staff_id' => $f['staff']->id]),
        ]);
    }
    $transfer = app(TenantContext::class)->runFor(new TenantKey('school', $a['school']), fn () => StudentTransfer::factory()->create(['from_school_id' => $a['school'], 'to_school_id' => $b['school'], 'student_id' => $a['student'], 'initiated_by' => $a['actor']]));
    foreach ([$a['school'], $b['school'], $c] as $school) {
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $a, $b, $c, $rows, $transfer): void {
            expect(StudentTransfer::query()->whereKey($transfer->id)->exists())->toBe($school !== $c);
            expect(fn () => StudentTransfer::query()->withoutGlobalScopes()->get())->toThrow(LogicException::class);
            expect(fn () => StudentTransfer::query()->whereRaw('1 = 1 OR 1 = 1')->get())->toThrow(LogicException::class);
            expect(fn () => DB::table('idt_student_transfers')->get())->toThrow(LogicException::class);
            if ($school === $a['school']) {
                foreach ($rows[$b['school']] as $row) {
                    expect($row::query()->whereKey($row->id)->exists())->toBeFalse();
                    expect(fn () => $row->save())->toThrow(LogicException::class);
                }
            }
            if ($school === $c) {
                expect(fn () => $transfer->saveQuietly())->toThrow(LogicException::class);
                expect(fn () => $transfer->deleteQuietly())->toThrow(LogicException::class);
                expect(fn () => $transfer->refresh())->toThrow(ModelNotFoundException::class);
            }
        });
    }
    expect(fn () => StudentTransfer::query()->get())->toThrow(LogicException::class);
    app(TenantContext::class)->runFor(TenantKey::platform(), operation: function (): void {
        expect(fn () => StudentTransfer::query()->get())->toThrow(LogicException::class);
    });
});

it('ContingentFoundation adds exactly nine operations and executes each through real named Actions', function (): void {
    $f = contingentFoundationFixture();
    $writer = app(EnrollmentService::class);
    expect(array_map(fn (ReflectionMethod $m) => $m->name, (new ReflectionClass(EnrollmentService::class))->getMethods()))->toHaveCount(10);
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f, $writer): void {
        $classId = contingentFoundationEdge('class_transfer.execute', function () use ($writer, $f): string {
            $writer->closeClassEnrollment(classEnrollmentId: $f['classEpisode']->id, leftAt: '2026-09-02', leftReason: 'class_transfer', exitOrderId: $f['order']);

            return $writer->openClassEnrollment(studentId: $f['student'], schoolId: $f['school'], classId: $f['otherClass']->id, enrolledAt: '2026-09-02', entryOrderId: $f['order']);
        });
        contingentFoundationEdge('leave.grant', function () use ($writer, $f, $classId): string {
            $writer->closeClassEnrollment(classEnrollmentId: $classId, leftAt: '2026-09-03', leftReason: 'academic_leave', exitOrderId: $f['order']);
            $writer->markSchoolStatus(enrollmentId: $f['episode']->id, status: 'academic_leave');

            return $f['episode']->id;
        });
        $leaveId = contingentFoundationEdge('leave.open_episode', fn () => $writer->openLeaveEpisode(enrollmentId: $f['episode']->id, startsAt: '2026-09-03', plannedUntil: '2026-09-07', actorId: $f['actor']));
        contingentFoundationEdge('leave.extend', function () use ($writer, $leaveId): string {
            $writer->extendLeaveEpisode(leaveId: $leaveId, plannedUntil: '2026-09-09');

            return $leaveId;
        });
        contingentFoundationEdge('leave.close_episode', function () use ($writer, $leaveId): string {
            $writer->closeLeaveEpisode(leaveId: $leaveId, endedAt: '2026-09-08');

            return $leaveId;
        });
        $classId = contingentFoundationEdge('leave.return', function () use ($writer, $f): string {
            $writer->markSchoolStatus(enrollmentId: $f['episode']->id, status: 'active');

            return $writer->openClassEnrollment(studentId: $f['student'], schoolId: $f['school'], classId: $f['class']->id, enrolledAt: '2026-09-08', entryOrderId: $f['order']);
        });
        contingentFoundationEdge('form.change', function () use ($writer, $f): string {
            $writer->changeEducationForm(enrollmentId: $f['episode']->id, educationForm: 'distance');

            return $f['episode']->id;
        });
        contingentFoundationEdge('expulsion.finalize', function () use ($writer, $f, $classId): string {
            $writer->closeClassEnrollment(classEnrollmentId: $classId, leftAt: '2026-09-09', leftReason: 'withdrawal', exitOrderId: $f['order']);
            $writer->closeSchoolEpisode(enrollmentId: $f['episode']->id, leftAt: '2026-09-09', exitBasis: 'parent_decision', exitOrderId: $f['order']);

            return $f['episode']->id;
        });
        $new = contingentFoundationEdge('transfer.accept', fn () => $writer->openSchoolEpisode(studentId: $f['student'], schoolId: $f['school'], educationForm: 'full_time', enrolledAt: '2026-09-10', entryBasis: 'transfer_in', entryOrderId: $f['order']));
        expect($new)->not->toBe($f['episode']->id);
        expect(StudentEnrollment::query()->where(column: 'student_id', operator: '=', value: $f['student'])->count())->toBe(3);
        expect(EnrollmentLeave::query()->findOrFail($leaveId)->ended_at?->format('Y-m-d'))->toBe('2026-09-08');
        expect(SchoolEnrollment::query()->findOrFail($f['episode']->id)->status->value)->toBe('left');
    });
});

it('ContingentFoundation refuses direct writer calls, writes from Guard or Policy, and unapproved edges', function (): void {
    $f = contingentFoundationFixture();
    $writer = app(EnrollmentService::class);
    $calls = [
        fn () => $writer->closeSchoolEpisode(enrollmentId: $f['episode']->id, leftAt: '2026-09-04', exitBasis: 'other', exitOrderId: $f['order']),
        fn () => $writer->openSchoolEpisode(studentId: $f['student'], schoolId: $f['school'], educationForm: 'full_time', enrolledAt: '2026-09-04', entryBasis: 'initial', entryOrderId: $f['order']),
        fn () => $writer->markSchoolStatus(enrollmentId: $f['episode']->id, status: 'academic_leave'),
        fn () => $writer->closeClassEnrollment(classEnrollmentId: $f['classEpisode']->id, leftAt: '2026-09-04', leftReason: 'academic_leave', exitOrderId: $f['order']),
        fn () => $writer->openClassEnrollment(studentId: $f['student'], schoolId: $f['school'], classId: $f['class']->id, enrolledAt: '2026-09-04', entryOrderId: $f['order']),
        fn () => $writer->openLeaveEpisode(enrollmentId: $f['episode']->id, startsAt: '2026-09-04', plannedUntil: null, actorId: $f['actor']),
        fn () => $writer->extendLeaveEpisode(leaveId: $f['episode']->id, plannedUntil: '2026-09-05'),
        fn () => $writer->closeLeaveEpisode(leaveId: $f['episode']->id, endedAt: '2026-09-05'),
        fn () => $writer->changeEducationForm(enrollmentId: $f['episode']->id, educationForm: 'distance'),
    ];
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f, $calls): void {
        foreach ($calls as $call) {
            expect($call)->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        }
        expect(fn () => contingentFoundationEdge('leave.grant', fn () => $f['episode']->id, guard: function () use ($calls): bool {
            $calls[2]();

            return true;
        }))->toThrow(LogicException::class);
        expect(fn () => contingentFoundationEdge('leave.grant', fn () => $f['episode']->id, policy: function () use ($calls): bool {
            $calls[2]();

            return true;
        }))->toThrow(LogicException::class);
        expect(fn () => contingentFoundationEdge('other.write', function () use ($calls, $f): string {
            $calls[2]();

            return $f['episode']->id;
        }))->toThrow(LogicException::class);
        expect(SchoolEnrollment::query()->findOrFail($f['episode']->id)->status->value)->toBe('active');
    });
});

it('ContingentFoundation changes coordinator status only through a registered transition and rolls back nested machines', function (): void {
    $f = contingentFoundationFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f): void {
        $expulsion = StudentExpulsion::factory()->create(['school_id' => $f['school'], 'student_id' => $f['student'], 'enrollment_id' => $f['episode']->id, 'initiated_by' => $f['actor']]);
        $verification = StaffVerification::factory()->create(['school_id' => $f['school'], 'school_staff_id' => $f['staff']->id]);
        expect(fn () => StudentExpulsion::query()->whereKey($expulsion->id)->update(['status' => 'approved']))->toThrow(LogicException::class);
        expect(fn () => DB::update(query: 'UPDATE idt_student_expulsions SET status = ? WHERE id = ?', bindings: ['approved', $expulsion->id]))->toThrow(LogicException::class);
        $expulsion->status = ExpulsionStatus::Approved;
        expect(fn () => $expulsion->save())->toThrow(LogicException::class);
        $machines = app(StateMachinePort::class);
        $machines->register(subjectType: 'foundation_nested_expulsion', modelClass: StudentExpulsion::class, edges: [new NamedTransition(name: 'foundation.take_in_review', from: ['requested'], to: 'in_review', guard: fn () => true, policy: fn () => true, action: function () use ($machines, $verification): void {
            $machines->fire(edge: 'vetting.start_prescreen', subjectType: 'vetting', subjectId: $verification->id);
            throw new LogicException('inner action failed');
        })]);
        expect(fn () => $machines->fire(edge: 'foundation.take_in_review', subjectType: 'foundation_nested_expulsion', subjectId: $expulsion->id))->toThrow(LogicException::class, 'inner action failed');
        expect($expulsion->refresh()->status->value)->toBe('requested');
        expect($verification->refresh()->status->value)->toBe('submitted');
        expect(AuditLog::query()->count())->toBe(0);
        expect($machines->fire(edge: 'vetting.start_prescreen', subjectType: 'vetting', subjectId: $verification->id))->toBe('prescreen');
    });
});

it('ContingentFoundation declares eight processes and ten validated event envelopes with all route categories', function (): void {
    expect(app(MachineRegistry::class)->topologies())->toHaveCount(8);
    /** @var array{events:list<array{name:string,class:class-string<DomainEvent>,payload_fields:list<array{name:string,type:'uuid'|'date'|'enum',required:bool,values?:non-empty-list<string>}>}>} $registry */
    $registry = json_decode(file_get_contents(base_path('modules/school/Contingent/resources/events-registry.json')) ?: throw new LogicException('Missing event registry.'), true, flags: JSON_THROW_ON_ERROR);
    $events = array_filter($registry['events'], fn (array $event) => $event['name'] !== 'contingent.enrollment.activated');
    expect($events)->toHaveCount(10);
    /** @var array<string,array{category:string,audience:string,entity_field?:string,visibility?:string}> $routes */
    $routes = require base_path('modules/notifications/Notifications/resources/event-routing.php');
    $school = School::factory()->create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($events, $routes): void {
        $categories = [];
        foreach ($events as $event) {
            expect($routes)->toHaveKey($event['name']);
            $categories[] = $routes[$event['name']]['category'];
            $payload = [];
            foreach ($event['payload_fields'] as $field) {
                if (! $field['required']) {
                    continue;
                }
                $payload[$field['name']] = match ($field['type']) {
                    'uuid' => (string) Str::uuid(), 'date' => '2026-09-01', 'enum' => ($field['values'] ?? throw new LogicException('Missing enum values.'))[0]
                };
            }
            $envelope = new $event['class'](tenant: app(TenantContext::class), registry: app(EventRegistry::class), payload: $payload);
            expect($envelope->schemaVersion)->toBe(1);
            expect(fn () => new $event['class'](tenant: app(TenantContext::class), registry: app(EventRegistry::class), payload: [...$payload, 'reason' => 'private narrative']))->toThrow(LogicException::class);
        }
        expect(array_values(array_unique($categories)))->toEqualCanonicalizing(['enrollment', 'schedule', 'moderation']);
    });
});

/** @property string $id
 * @property string $education_form
 * @property string|null $ended_at
 */
final class ContingentFoundationStateCarrier extends Model
{
    use BelongsToTenant, HasStateMachine;

    protected $table = 'contingent_foundation_state_carriers';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}

it('ContingentFoundation supports alternative and derived carriers and forbids composition from Guard', function (): void {
    Schema::create('contingent_foundation_state_carriers', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->uuid('school_id');
        $table->string('education_form');
        $table->date('ended_at')->nullable();
        $table->timestamps();
    });
    $school = School::factory()->create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
        $row = ContingentFoundationStateCarrier::query()->create(['id' => (string) Str::uuid(), 'school_id' => $school, 'education_form' => 'full_time']);
        $machines = app(StateMachinePort::class);
        $machines->register(subjectType: 'foundation_form', modelClass: ContingentFoundationStateCarrier::class, edges: [new NamedTransition(name: 'form.change', from: ['full_time'], to: 'distance', guard: fn () => true, policy: fn () => true, action: fn () => null)], carrier: new NamedStateCarrier(fields: ['education_form'], read: fn (array $snapshot): string => TypedArray::string($snapshot, 'education_form'), changes: fn (string $target): array => ['education_form' => $target]));
        $machines->register(subjectType: 'foundation_leave', modelClass: ContingentFoundationStateCarrier::class, edges: [new NamedTransition(name: 'leave.close_episode', from: ['open'], to: 'closed', guard: fn () => true, policy: fn () => true, action: fn () => null)], carrier: new NamedStateCarrier(fields: ['ended_at'], read: fn (array $snapshot): string => $snapshot['ended_at'] === null ? 'open' : 'closed', changes: fn (string $target, array $payload): array => ['ended_at' => $payload['ended_at']]));
        expect(fn () => contingentFoundationEdge('outer.inspect', fn () => $row->id, guard: function () use ($machines, $row): bool {
            $machines->fire(edge: 'form.change', subjectType: 'foundation_form', subjectId: $row->id);

            return true;
        }))->toThrow(LogicException::class, 'composition');
        expect($row->refresh()->education_form)->toBe('full_time');
        expect(fn () => ContingentFoundationStateCarrier::query()->whereKey($row->id)->update(['education_form' => 'distance']))->toThrow(LogicException::class);
        expect($machines->fire(edge: 'form.change', subjectType: 'foundation_form', subjectId: $row->id))->toBe('distance');
        expect($machines->fire(edge: 'leave.close_episode', subjectType: 'foundation_leave', subjectId: $row->id, payload: ['ended_at' => '2026-09-04']))->toBe('closed');
        expect($row->refresh()->ended_at)->toBe('2026-09-04');
    });
});

it('ContingentFoundation rolls back enrollment effects and prevents an inner Guard inheriting outer Action rights', function (): void {
    $f = contingentFoundationFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f): void {
        $writer = app(EnrollmentService::class);
        expect(fn () => contingentFoundationEdge('leave.grant', function () use ($writer, $f): string {
            $writer->markSchoolStatus(enrollmentId: $f['episode']->id, status: 'academic_leave');
            throw new LogicException('rollback effects');
        }))->toThrow(LogicException::class, 'rollback effects');
        expect($f['episode']->refresh()->status->value)->toBe('active');
        expect(fn () => contingentFoundationEdge('leave.grant', function () use ($writer, $f): string {
            return contingentFoundationEdge('leave.grant', fn () => $f['episode']->id, guard: function () use ($writer, $f): bool {
                $writer->markSchoolStatus(enrollmentId: $f['episode']->id, status: 'academic_leave');

                return true;
            });
        }))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect($f['episode']->refresh()->status->value)->toBe('active');
        expect(AuditLog::query()->count())->toBe(0);
    });
});

it('ContingentFoundation routes staff verification to the declared user without adding their parents', function (): void {
    $staff = User::factory()->create();
    $parent = User::factory()->create();
    ParentLink::factory()->create(['student_id' => $staff->id, 'parent_id' => $parent->id]);
    $school = School::factory()->create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($staff): void {
        $event = new EventEnvelopeData(eventId: (string) Str::uuid(), name: 'contingent.staff_verification.resolved', schemaVersion: 1, occurredAt: new DateTimeImmutable, schoolId: app(TenantContext::class)->key()->storedId(), actor: ['type' => 'system', 'id' => null], payload: ['user_id' => $staff->id]);
        /** @var array<string,array{category:string,audience:string,entity_field?:string,visibility?:string}> $routes */
        $routes = require base_path('modules/notifications/Notifications/resources/event-routing.php');
        $recipients = app(ResolveRecipients::class)->resolve(event: $event, route: $routes[$event->name]);
        expect($recipients)->toBe([$staff->id]);
    });
});

it('ContingentFoundation reads actual enrollment form and leave state while their Actions use the single owner port', function (): void {
    $f = contingentFoundationFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f): void {
        $writer = app(EnrollmentService::class);
        $machines = app(StateMachinePort::class);
        $machines->register(subjectType: 'foundation_owned_form', modelClass: SchoolEnrollment::class, edges: [new NamedTransition(name: 'form.change', from: ['full_time'], to: 'distance', guard: fn () => true, policy: fn () => true, action: fn () => $writer->changeEducationForm(enrollmentId: $f['episode']->id, educationForm: 'distance'))], carrier: new NamedStateCarrier(fields: ['education_form'], read: fn (array $snapshot): string => TypedArray::string($snapshot, 'education_form')));
        expect($machines->fire(edge: 'form.change', subjectType: 'foundation_owned_form', subjectId: $f['episode']->id))->toBe('distance');
        expect($f['episode']->refresh()->education_form->value)->toBe('distance');
        $leaveId = contingentFoundationEdge('leave.open_episode', fn () => $writer->openLeaveEpisode(enrollmentId: $f['episode']->id, startsAt: '2026-09-02', plannedUntil: null, actorId: $f['actor']));
        $machines->register(subjectType: 'foundation_owned_leave', modelClass: EnrollmentLeave::class, edges: [new NamedTransition(name: 'leave.close_episode', from: ['open'], to: 'closed', guard: fn () => true, policy: fn () => true, action: fn () => $writer->closeLeaveEpisode(leaveId: $leaveId, endedAt: '2026-09-04'))], carrier: new NamedStateCarrier(fields: ['ended_at'], read: fn (array $snapshot): string => $snapshot['ended_at'] === null ? 'open' : 'closed'));
        expect($machines->fire(edge: 'leave.close_episode', subjectType: 'foundation_owned_leave', subjectId: $leaveId))->toBe('closed');
        expect(fn () => EnrollmentLeave::query()->whereKey($leaveId)->update(['ended_at' => '2026-09-05']))->toThrow(LogicException::class);
    });
});

it('ContingentFoundation backfills legacy leave rows reversibly and preserves original temporal constraints', function (): void {
    $f = contingentFoundationFixture();
    $leaveId = app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), fn () => EnrollmentLeave::factory()->create(['enrollment_id' => $f['episode']->id, 'created_by' => $f['actor'], 'starts_at' => '2026-09-02'])->id);
    /** @var Migration $migration */
    $migration = require base_path('modules/school/Contingent/database/migrations/2026_09_14_060103_add_school_id_and_open_episode_unique_to_idt_enrollment_leaves.php');
    if (! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
        throw new LogicException('Expected reversible migration.');
    }
    $migration->down();
    expect(Schema::hasColumn('idt_enrollment_leaves', 'school_id'))->toBeFalse();
    $migration->up();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f, $leaveId): void {
        expect(EnrollmentLeave::query()->whereKey($leaveId)->firstOrFail()->school_id)->toBe($f['school']);
        expect(fn () => DB::transaction(fn () => EnrollmentLeave::factory()->create(['enrollment_id' => $f['episode']->id, 'created_by' => $f['actor'], 'starts_at' => '2026-09-04'])))->toThrow(QueryException::class);
    });
});

it('ContingentFoundation covers revised promotion declarations and canonical cancellation and conditional grain consumers', function (): void {
    $topology = app(MachineRegistry::class)->topologies()['promotion'];
    foreach (['promote_conditionally', 'clear_debt', 'reroute_after_debt', 'retain_after_debt'] as $edge) {
        expect($topology)->toHaveKey('promotion.'.$edge);
    }
    $f = contingentFoundationFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f): void {
        $writer = app(EnrollmentService::class);
        $classId = contingentFoundationEdge('promotion.promote_conditionally', function () use ($f, $writer): string {
            $writer->closeClassEnrollment(classEnrollmentId: $f['classEpisode']->id, leftAt: '2026-09-03', leftReason: 'year_end', exitOrderId: $f['order']);

            return $writer->openClassEnrollment(studentId: $f['student'], schoolId: $f['school'], classId: $f['otherClass']->id, enrolledAt: '2026-09-03', entryOrderId: $f['order']);
        });
        $classId = contingentFoundationEdge('promotion.retain_after_debt', function () use ($f, $writer, $classId): string {
            $writer->closeClassEnrollment(classEnrollmentId: $classId, leftAt: '2026-09-04', leftReason: 'year_end', exitOrderId: $f['order']);

            return $writer->openClassEnrollment(studentId: $f['student'], schoolId: $f['school'], classId: $f['class']->id, enrolledAt: '2026-09-04', entryOrderId: $f['order']);
        });
        contingentFoundationEdge('expulsion.finalize', function () use ($classId, $writer, $f): string {
            $writer->closeClassEnrollment(classEnrollmentId: $classId, leftAt: '2026-09-05', leftReason: 'withdrawal', exitOrderId: $f['order']);

            return $classId;
        });
        contingentFoundationEdge('transfer.cancel', function () use ($f, $writer): string {
            $writer->closeSchoolEpisode(enrollmentId: $f['episode']->id, leftAt: '2026-09-05', exitBasis: 'other', exitOrderId: $f['order']);

            return $f['episode']->id;
        });
        expect($f['episode']->refresh()->status->value)->toBe('left');
    });
});

it('ContingentFoundation executes a transfer status carrier with its exact dual-school scope', function (): void {
    $f = contingentFoundationFixture();
    $otherSchool = School::factory()->create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']), function () use ($f, $otherSchool): void {
        $transfer = StudentTransfer::factory()->create(['from_school_id' => $f['school'], 'to_school_id' => $otherSchool, 'student_id' => $f['student'], 'initiated_by' => $f['actor']]);
        $machines = app(StateMachinePort::class);
        $machines->register(subjectType: 'foundation_transfer', modelClass: StudentTransfer::class, edges: [new NamedTransition(name: 'transfer.submit', from: ['draft'], to: 'pending_donor', guard: fn () => true, policy: fn () => true, action: fn () => null)]);
        expect($machines->fire(edge: 'transfer.submit', subjectType: 'foundation_transfer', subjectId: $transfer->id))->toBe('pending_donor');
        expect($transfer->refresh()->status->value)->toBe('pending_donor');
        expect(fn () => StudentTransfer::query()->whereKey($transfer->id)->update(['status' => 'approved']))->toThrow(LogicException::class);
    });
});
