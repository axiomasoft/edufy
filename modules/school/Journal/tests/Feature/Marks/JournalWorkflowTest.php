<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\BehaviorWriter;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\DisputeWriter;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\ParentVisibility;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Tests\Feature\Marks\JournalFixture;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use Tests\Support\EnrollmentFixture;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;
use Timetable\Application\Materialization\MaterializeSchedule;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class]);
    // Узкая фикстура канонических настроек; проверяется настоящий SettingsPort.
    foreach ([
        ['jrn.behavior_note_parent_visible_default', 'bool', true, null],
        ['jrn.parent_sees_marks_delay_hours', 'int', 0, ['min' => 0, 'max' => 72]],
        ['jrn.parent_sees_behavior_delay_hours', 'int', 0, ['min' => 0, 'max' => 72]],
        ['jrn.dispute_hides_mark_pending_review', 'bool', false, null],
        ['sch.materialization_horizon_days', 'int', 14, ['min' => 1, 'max' => 90]],
        ['sch.week_parity_rule', 'enum', 'iso_calendar_week', ['enum' => ['iso_calendar_week', 'term_relative']]],
    ] as [$key, $type, $default, $constraints]) {
        SetDefinition::query()->firstOrCreate(['key' => $key], ['category' => str_starts_with($key, 'jrn.') ? 'journal' : 'schedule', 'value_type' => $type, 'default_value' => $default, 'constraints' => $constraints, 'scope_levels' => ['school'], 'description' => 'Каноническая настройка фикстуры P4.2', 'is_active' => true]);
    }
});

it('keeps independent grades for one lesson and selects the leaf of a three-version chain', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $writer = app(MarkWriter::class);
        $a = $writer->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
        $b = $writer->record(input: JournalFixture::input(fixture: $f, value: '5'), actorId: $f['teacher']->id);
        $second = $writer->correct(markId: $a->id, value: '4', actorId: $f['teacher']->id);
        $third = $writer->correct(markId: $second->id, value: '5', actorId: $f['teacher']->id);
        $effective = $writer->effective(rootIds: [$a->rootId, $b->rootId]);
        expect($effective)->toHaveCount(2)->and($effective[$a->rootId]->id)->toBe($third->id)
            ->and($effective[$b->rootId]->id)->toBe($b->id)
            ->and($third->rootId)->toBe($a->id)->and($third->correctsMarkId)->toBe($second->id)
            ->and(Mark::query()->findOrFail($a->id)->value)->toBe('3')
            ->and(Mark::query()->count())->toBe(4);
        expect(fn () => $writer->correct(markId: $a->id, value: '2', actorId: $f['teacher']->id))->toThrow(JournalException::class);
    });
});

it('uses historical class membership when recording a past lesson after the student leaves', function (): void {
    $f = JournalFixture::make();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        EnrollmentFixture::run(operation: fn () => StudentEnrollment::query()->where('student_id', $f['student']->id)->update(['left_at' => '2026-09-20', 'is_active' => false]));
        $mark = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
        $correction = app(MarkWriter::class)->correct(markId: $mark->id, value: '4', actorId: $f['teacher']->id);
        $row = Mark::query()->findOrFail($correction->id);
        expect($row->class_session_id)->toBe($f['session']->id)->and($row->term_id)->toBe($f['term']->id)
            ->and($row->class_subject_id)->toBe($f['subject']->id)->and($row->student_id)->toBe($f['student']->id)
            ->and($correction->rootId)->toBe($mark->id);
        $today = new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'current', value: '3', scaleId: $f['scale']->id);
        expect(fn () => app(MarkWriter::class)->record(input: $today, actorId: $f['teacher']->id))->toThrow(JournalException::class);
    });
});

it('rejects model, quiet and bulk writes to existing marks', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $id = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id)->id;
        $mark = Mark::query()->findOrFail($id);
        foreach ([fn () => $mark->update(['value' => '4']), fn () => $mark->delete(), fn () => $mark->save(), fn () => $mark->saveQuietly(), fn () => $mark->deleteQuietly(), fn () => Mark::query()->whereKey($id)->update(['value' => '4']), fn () => Mark::query()->whereKey($id)->delete(), fn () => $mark->increment('weight')] as $write) {
            expect($write)->toThrow(LogicException::class);
        }
        foreach ([fn () => Mark::query()->whereKey($id)->increment('weight'), fn () => Mark::query()->whereKey($id)->decrement('weight'), fn () => Mark::query()->whereKey($id)->incrementEach(['weight' => 1]), fn () => Mark::query()->whereKey($id)->decrementEach(['weight' => 1]), fn () => Mark::query()->whereKey($id)->forceDelete(), fn () => Mark::query()->upsert([], ['id'])] as $write) {
            expect($write)->toThrow(LogicException::class);
        }
        expect($mark->fresh()->value)->toBe('3')->and($mark->fresh()->weight)->toBe('1.00');
    });
});

it('rejects a mismatched scale, invalid value and unrelated teacher while accepting a school administrator', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $other = GradeScale::factory()->create(['school_id' => $f['school']->id]);
        $input = new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'current', value: '3', scaleId: $other->id);
        expect(fn () => app(MarkWriter::class)->record(input: $input, actorId: $f['teacher']->id))->toThrow(JournalException::class);
        expect(fn () => app(MarkWriter::class)->record(input: JournalFixture::input(fixture: $f, value: '6'), actorId: $f['teacher']->id))->toThrow(JournalException::class);
        $outsider = User::factory()->create();
        SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $outsider->id, 'position' => 'teacher']);
        expect(fn () => app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $outsider->id))->toThrow(JournalException::class);
        $admin = User::factory()->create();
        SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $admin->id, 'position' => 'admin']);
        expect(app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $admin->id)->value)->toBe('3');
    });
});

it('allows the effective substitute to conduct and grade a lesson without moving corrections from its original session', function (): void {
    $f = JournalFixture::make(conduct: false);
    $otherSchool = School::factory()->create();
    $otherSchoolTeacher = User::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $otherSchool->id), function () use ($otherSchool, $otherSchoolTeacher): void {
        SchoolStaff::factory()->create(['school_id' => $otherSchool->id, 'user_id' => $otherSchoolTeacher->id, 'position' => 'teacher']);
    });
    JournalFixture::run(fixture: $f, operation: function () use ($f, $otherSchoolTeacher): void {
        $substitute = User::factory()->create();
        $otherSubjectTeacher = User::factory()->create();
        SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $substitute->id, 'position' => 'teacher']);
        SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $otherSubjectTeacher->id, 'position' => 'teacher']);
        ClassSubject::factory()->create(['school_id' => $f['school']->id, 'class_id' => $f['class']->id, 'group_id' => null, 'teacher_id' => $otherSubjectTeacher->id, 'scale_id' => $f['scale']->id, 'discipline_id' => Discipline::factory()]);
        $schedule = BellSchedule::factory()->create(['school_id' => $f['school']->id]);
        $period = Period::factory()->create(['school_id' => $f['school']->id, 'bell_schedule_id' => $schedule->id]);
        $room = Room::factory()->create(['school_id' => $f['school']->id]);
        $entry = TimetableEntry::factory()->createQuietly(['school_id' => $f['school']->id, 'class_id' => $f['class']->id, 'group_id' => null, 'class_subject_id' => $f['subject']->id, 'period_id' => $period->id, 'room_id' => $room->id, 'weekday' => 1, 'valid_from' => '2026-09-01']);
        LessonChange::factory()->createQuietly(['school_id' => $f['school']->id, 'timetable_entry_id' => $entry->id, 'date' => '2026-09-14', 'change_type' => 'substituted', 'substitute_teacher_id' => $substitute->id, 'created_by' => $f['teacher']->id]);
        $f['session']->delete();
        app(MaterializeSchedule::class)->execute(schoolId: $f['school']->id, from: '2026-09-14', to: '2026-09-14');
        $session = ClassSession::query()->sole();
        $input = new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'current', value: '3', scaleId: $f['scale']->id, classSessionId: $session->id, termId: $f['term']->id);

        app(ClassSessionWriter::class)->conduct(sessionId: $session->id, actorId: $substitute->id, topic: 'Урок замены');

        $writer = app(MarkWriter::class);
        $mark = $writer->record(input: $input, actorId: $substitute->id);
        $otherSubjectMark = $writer->record(input: new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'current', value: '4', scaleId: $f['scale']->id, classSessionId: $session->id, termId: $f['term']->id), actorId: $substitute->id);
        $otherSchoolMark = $writer->record(input: new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'current', value: '2', scaleId: $f['scale']->id, classSessionId: $session->id, termId: $f['term']->id), actorId: $substitute->id);
        $withoutSession = new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'current', value: '5', scaleId: $f['scale']->id, termId: $f['term']->id);

        expect(fn () => $writer->record(input: $input, actorId: $f['teacher']->id))->toThrow(JournalException::class);
        expect(fn () => $writer->correct(markId: $otherSubjectMark->id, value: '3', actorId: $otherSubjectTeacher->id))->toThrow(JournalException::class);
        expect(fn () => $writer->correct(markId: $otherSchoolMark->id, value: '3', actorId: $otherSchoolTeacher->id))->toThrow(JournalException::class);
        $correction = $writer->correct(markId: $mark->id, value: '4', actorId: $substitute->id);

        expect($writer->record(input: $withoutSession, actorId: $f['teacher']->id)->value)->toBe('5')
            ->and(Mark::query()->findOrFail($correction->id)->class_session_id)->toBe($session->id);
    });
});

it('resolves a parent dispute without changing the mark and explicitly requests a correction', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $mark = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
        $before = Mark::query()->findOrFail($mark->id)->getAttributes();
        $writer = app(DisputeWriter::class);
        expect(fn () => $writer->open(markId: $mark->id, reason: 'Ошибка', actorId: User::factory()->create()->id))->toThrow(JournalException::class);
        $d = $writer->open(markId: $mark->id, reason: 'Прошу проверить', actorId: $f['parent']->id);
        expect(fn () => $writer->resolve(disputeId: $d->id, outcome: 'upheld', resolution: 'Ошибка', actorId: $f['teacher']->id))->toThrow(JournalException::class);
        expect($writer->review(disputeId: $d->id, actorId: $f['teacher']->id)->status)->toBe('under_review');
        $result = $writer->resolve(disputeId: $d->id, outcome: 'upheld', resolution: 'Требуется исправление', actorId: $f['teacher']->id);
        expect($result->correctionRequired)->toBeTrue()->and($result->markId)->toBe($mark->id)
            ->and(Mark::query()->findOrFail($mark->id)->getAttributes())->toBe($before);
        expect(fn () => $writer->review(disputeId: $d->id, actorId: $f['teacher']->id))->toThrow(JournalException::class);
    });
});

it('applies independent visibility delays, parent relationships, hidden notes and disputes across corrections', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $settings = app(SettingsPort::class);
        $settings->put(key: 'jrn.parent_sees_marks_delay_hours', level: 'school', scopeId: $f['school']->id, value: 2);
        $settings->put(key: 'jrn.parent_sees_behavior_delay_hours', level: 'school', scopeId: $f['school']->id, value: 1);
        $settings->put(key: 'jrn.dispute_hides_mark_pending_review', level: 'school', scopeId: $f['school']->id, value: true);
        $mark = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
        $note = app(BehaviorWriter::class)->record(studentId: $f['student']->id, sessionId: $f['session']->id, kind: 'praise', text: 'Хорошая работа', actorId: $f['teacher']->id);
        $hidden = app(BehaviorWriter::class)->record(studentId: $f['student']->id, sessionId: $f['session']->id, kind: 'remark', text: 'Наблюдение', actorId: $f['teacher']->id, visibleToParent: false);
        $policy = app(ParentVisibility::class);
        $early = new DateTimeImmutable('2026-09-14 11:59:59 UTC');
        $boundary = new DateTimeImmutable('2026-09-14 12:00:00 UTC');
        expect($policy->marks(markIds: [$mark->id], parentId: $f['parent']->id, at: $early)[$mark->id])->toBeFalse()
            ->and($policy->marks(markIds: [$mark->id], parentId: $f['parent']->id, at: $boundary)[$mark->id])->toBeTrue()
            ->and($policy->behavior(noteIds: [$note, $hidden], parentId: $f['parent']->id, at: $early))->toBe([$note => true, $hidden => false]);
        $d = app(DisputeWriter::class)->open(markId: $mark->id, reason: 'Ошибка', actorId: $f['parent']->id);
        $corrected = app(MarkWriter::class)->correct(markId: $mark->id, value: '4', actorId: $f['teacher']->id);
        expect($policy->marks(markIds: [$corrected->id], parentId: $f['parent']->id, at: $boundary)[$corrected->id])->toBeFalse();
        app(DisputeWriter::class)->review(disputeId: $d->id, actorId: $f['teacher']->id);
        app(DisputeWriter::class)->resolve(disputeId: $d->id, outcome: 'dismissed', resolution: 'Проверено', actorId: $f['teacher']->id);
        expect($policy->marks(markIds: [$corrected->id], parentId: $f['parent']->id, at: $boundary)[$corrected->id])->toBeTrue()
            ->and($policy->marks(markIds: [$mark->id], parentId: $f['parent']->id, at: $boundary)[$mark->id])->toBeFalse()
            ->and($policy->marks(markIds: [$corrected->id], parentId: User::factory()->create()->id, at: $boundary)[$corrected->id])->toBeFalse();
    });
});

it('rolls back the domain write when outbox publication fails', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $this->mock(EventBus::class)->shouldReceive('publish')->once()->andThrow(new RuntimeException('outbox unavailable'));
        expect(fn () => app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id))->toThrow(RuntimeException::class);
        expect(Mark::query()->count())->toBe(0)->and(DomainEventOutbox::query()->where(column: 'name', operator: '=', value: 'journal.mark.published')->count())->toBe(0);
    });
});

it('keeps another school and a missing tenant outside all grade reads', function (): void {
    $f = JournalFixture::make();
    $mark = JournalFixture::run(fixture: $f, operation: fn () => app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id));
    $other = School::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $other->id), function () use ($mark): void {
        expect(app(MarkWriter::class)->effective(rootIds: [$mark->rootId]))->toBe([]);
        expect(fn () => app(MarkWriter::class)->correct(markId: $mark->id, value: '4', actorId: $mark->studentId))->toThrow(ModelNotFoundException::class);
    });
    expect(fn () => app(MarkWriter::class)->effective(rootIds: [$mark->rootId]))->toThrow(LogicException::class);
});

it('preserves a conducted lesson through real rematerialization and never reopens it as planned', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $writer = app(ClassSessionWriter::class);
        $before = ClassSession::query()->findOrFail($f['session']->id)->getAttributes();
        app(MaterializeSchedule::class)->execute(schoolId: $f['school']->id, from: '2026-09-14', to: '2026-09-14');
        expect(ClassSession::query()->findOrFail($f['session']->id)->getAttributes())->toBe($before);
        expect(fn () => $writer->conduct(sessionId: $f['session']->id, actorId: $f['teacher']->id, topic: 'Снова'))->toThrow(JournalException::class);
        $writer->amend(sessionId: $f['session']->id, actorId: $f['teacher']->id, topic: 'Уточнённая тема');
        $writer->cancel(sessionId: $f['session']->id, actorId: $f['teacher']->id, reason: 'Проведение ошибочно внесено');
        $after = ClassSession::query()->findOrFail($f['session']->id);
        expect($after->status)->toBe('cancelled')->and($after->conducted_by)->toBe($f['teacher']->id);
        expect(fn () => $writer->conduct(sessionId: $after->id, actorId: $f['teacher']->id, topic: 'Снова'))->toThrow(JournalException::class);
    });
});

it('publishes all eight Journal event types with references in the same transactions', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $mark = app(MarkWriter::class)->record(input: JournalFixture::input($f), actorId: $f['teacher']->id);
        app(MarkWriter::class)->correct(markId: $mark->id, value: '4', actorId: $f['teacher']->id);
        app(BehaviorWriter::class)->record(studentId: $f['student']->id, sessionId: $f['session']->id, kind: 'remark', text: 'Текст не попадает в outbox', actorId: $f['teacher']->id);
        $d = app(DisputeWriter::class)->open(markId: $mark->id, reason: 'Причина не попадает в outbox', actorId: $f['student']->id);
        app(DisputeWriter::class)->review(disputeId: $d->id, actorId: $f['teacher']->id);
        app(DisputeWriter::class)->resolve(disputeId: $d->id, outcome: 'dismissed', resolution: 'Проверено', actorId: $f['teacher']->id);
        app(ClassSessionWriter::class)->amend(sessionId: $f['session']->id, actorId: $f['teacher']->id, topic: 'Уточнение');
        app(ClassSessionWriter::class)->cancel(sessionId: $f['session']->id, actorId: $f['teacher']->id, reason: 'Ошибка');
        $events = DomainEventOutbox::query()->where(column: 'name', operator: 'like', value: 'journal.%')->get();
        expect($events)->toHaveCount(8)->and($events->pluck('name')->unique())->toHaveCount(8);
        foreach ($events as $event) {
            expect(json_encode($event->payload))->not->toContain('Текст', 'Причина', 'Проверено', 'Уточнение');
        }
    });
});
