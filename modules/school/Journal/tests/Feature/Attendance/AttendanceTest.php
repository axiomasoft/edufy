<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Contracts\AbsenceDocument;
use Journal\Contracts\AbsenceInput;
use Journal\Contracts\AttendanceInput;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Queries\EpisodeDriftDetector;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-30 10:00:00', 'UTC'));
});

function attendanceWindow(array $f): array
{
    $f['session']->delete();
    $sessions = [];
    for ($day = CarbonImmutable::parse('2026-09-14'), $days = 0; $days < 10; $day = $day->addDay()) {
        if ($day->isWeekend()) {
            continue;
        }
        for ($lesson = 0; $lesson < 6; $lesson++) {
            $subject = ClassSubject::factory()->create(['school_id' => $f['school']->id, 'class_id' => $f['class']->id, 'group_id' => null, 'teacher_id' => $f['teacher']->id, 'discipline_id' => $f['subject']->discipline_id]);
            $sessions[] = ClassSession::factory()->create(['school_id' => $f['school']->id, 'class_subject_id' => $subject->id, 'date' => $day->toDateString(), 'planned_teacher_id' => $f['teacher']->id]);
        }
        $days++;
    }

    return $sessions;
}

function attendanceEpisode(array $f, ?string $endsOn = '2026-09-25'): string
{
    return app(AttendanceWriter::class)->declare(input: new AbsenceInput(studentId: $f['student']->id, startsOn: '2026-09-14', endsOn: $endsOn, reason: 'sick', excuseKind: 'medical_certificate', document: new AbsenceDocument(number: '123/Б', date: '2026-09-28', comment: 'Принесена позже')), actorId: $f['teacher']->id);
}

it('Attendance derives all 60 lessons of ten school days and repeating an episode is a snapshot no-op', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        attendanceWindow($f);
        $id = attendanceEpisode($f);
        expect(Attendance::query()->count())->toBe(60)->and(AttendanceEpisodeEffect::query()->count())->toBe(60);
        $snapshot = Attendance::query()->orderBy('id')->get()->map->getAttributes()->all();
        $effects = AttendanceEpisodeEffect::query()->orderBy('id')->get()->map->getAttributes()->all();
        $event = DomainEventOutbox::query()->where('name', 'journal.absence_episode.applied')->firstOrFail();
        expect($event->payload['affected_count'])->toBe(60)->and($event->payload['episode_id'])->toBe($id);
        $events = DomainEventOutbox::query()->count();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHour());
        expect(app(AttendanceWriter::class)->apply(episodeId: $id, actorId: $f['teacher']->id))->toBe(0)
            ->and(Attendance::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($snapshot)
            ->and(AttendanceEpisodeEffect::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($effects)
            ->and(DomainEventOutbox::query()->count())->toBe($events);
        $document = AbsenceEpisode::query()->findOrFail($id)->document();
        expect($document->number)->toBe('123/Б')->and($document->date)->toBe('2026-09-28')->and($document->comment)->toBe('Принесена позже');
    });
});

it('Attendance retro-excuses absent marks while preserving presence and late facts and later manual overrides', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $sessions = attendanceWindow($f);
        $writer = app(AttendanceWriter::class);
        foreach (['absent', 'present', 'late', 'remote'] as $i => $status) {
            $writer->mark(sessionId: $sessions[$i]->id, marks: [new AttendanceInput(studentId: $f['student']->id, status: $status, minutesLate: $status === 'late' ? 7 : null, comment: 'Учитель')], actorId: $f['teacher']->id);
        }
        $id = attendanceEpisode($f);
        expect($writer->apply(episodeId: $id, actorId: $f['teacher']->id, confirm: true))->toBe(57);
        expect(Attendance::query()->where('status', 'excused')->count())->toBe(57);
        foreach (['present', 'late', 'remote'] as $i => $status) {
            expect(Attendance::query()->where('class_session_id', $sessions[$i + 1]->id)->firstOrFail()->status->value)->toBe($status);
        }
        $writer->mark(sessionId: $sessions[4]->id, marks: [new AttendanceInput(studentId: $f['student']->id, status: 'absent', comment: 'Ручная после справки')], actorId: $f['teacher']->id);
        expect($writer->apply(episodeId: $id, actorId: $f['teacher']->id))->toBe(0);
        $manual = Attendance::query()->where('class_session_id', $sessions[4]->id)->firstOrFail();
        expect($manual->source)->toBe('manual')->and($manual->status->value)->toBe('absent');
        expect($writer->revert(episodeId: $id, actorId: $f['teacher']->id))->toBe(56);
        expect(Attendance::query()->count())->toBe(5)
            ->and(Attendance::query()->where('class_session_id', $sessions[0]->id)->firstOrFail()->comment)->toBe('Учитель')
            ->and(Attendance::query()->where('source', 'episode')->count())->toBe(0)
            ->and($writer->revert(episodeId: $id, actorId: $f['teacher']->id))->toBe(0);
    });
});

it('Attendance shortens an episode and detects intentionally drifted derived rows', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        attendanceWindow($f);
        $id = attendanceEpisode($f);
        expect(app(AttendanceWriter::class)->revert(episodeId: $id, actorId: $f['teacher']->id, endsOn: '2026-09-18'))->toBe(30)
            ->and(Attendance::query()->count())->toBe(30)
            ->and(app(EpisodeDriftDetector::class)->ids())->toBe([]);
        $row = Attendance::query()->firstOrFail();
        $row->update(['date' => '2026-10-01']);
        expect(app(EpisodeDriftDetector::class)->ids())->toBe([$row->id]);
    });
});

it('Attendance mass marking enforces uniqueness and atomically rejects an invalid student', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $writer = app(AttendanceWriter::class);
        $mark = new AttendanceInput(studentId: $f['student']->id, status: 'present');
        expect($writer->mark(sessionId: $f['session']->id, marks: [$mark], actorId: $f['teacher']->id))->toBe(1)
            ->and($writer->mark(sessionId: $f['session']->id, marks: [$mark], actorId: $f['teacher']->id))->toBe(1)
            ->and(Attendance::query()->count())->toBe(1);
        expect(fn () => $writer->mark(sessionId: $f['session']->id, marks: [new AttendanceInput(studentId: $f['student']->id, status: 'absent'), $mark], actorId: $f['teacher']->id))->toThrow(JournalException::class);
        expect(Attendance::query()->firstOrFail()->status->value)->toBe('present');
        DB::statement('SAVEPOINT attendance_unique');
        try {
            expect(fn () => Attendance::query()->create([...Attendance::query()->firstOrFail()->getAttributes(), 'id' => (string) Str::uuid7()]))->toThrow(QueryException::class);
        } finally {
            DB::statement('ROLLBACK TO SAVEPOINT attendance_unique');
        }
    });
});

it('Attendance isolates episodes across schools and rejects parent writes', function (): void {
    $f = JournalFixture::make(conduct: false);
    $id = JournalFixture::run(fixture: $f, operation: fn () => attendanceEpisode($f));
    $other = School::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $other->id), function () use ($id): void {
        expect(AbsenceEpisode::query()->find($id))->toBeNull()->and(app(EpisodeDriftDetector::class)->ids())->toBe([]);
    });
    JournalFixture::run(fixture: $f, operation: function () use ($f, $id): void {
        expect(fn () => app(AttendanceWriter::class)->apply(episodeId: $id, actorId: $f['parent']->id))->toThrow(JournalException::class);
    });
});

it('Attendance rolls back the episode and all derived effects when outbox publication fails', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $this->mock(EventBus::class)->shouldReceive('publish')->andThrow(new RuntimeException('outbox failure'));
        expect(fn () => attendanceEpisode($f))->toThrow(RuntimeException::class, 'outbox failure');
        expect(AbsenceEpisode::query()->count())->toBe(0)->and(Attendance::query()->count())->toBe(0)->and(AttendanceEpisodeEffect::query()->count())->toBe(0);
    });
});

it('Attendance validates document dates and bounded requisites without silently losing comments', function (): void {
    expect(fn () => (new AbsenceDocument(date: '2026-02-30'))->encode())->toThrow(JournalException::class)
        ->and(fn () => (new AbsenceDocument(number: str_repeat('А', 200), comment: 'Не потерять'))->encode())->toThrow(JournalException::class);
});

it('Attendance preserves a manual excused mark when a new episode is only declared', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        app(AttendanceWriter::class)->mark(sessionId: $f['session']->id, marks: [new AttendanceInput(studentId: $f['student']->id, status: 'excused', excuseType: 'family')], actorId: $f['teacher']->id);
        attendanceEpisode($f);
        expect(Attendance::query()->firstOrFail()->status->value)->toBe('excused')
            ->and(Attendance::query()->firstOrFail()->source)->toBe('manual');
    });
});

it('Attendance resolves confirmed over declared overlaps without reviving a cancelled lower episode', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $writer = app(AttendanceWriter::class);
        $a = attendanceEpisode($f);
        $b = attendanceEpisode($f);
        expect($writer->apply(episodeId: $b, actorId: $f['teacher']->id, confirm: true))->toBe(1)
            ->and(Attendance::query()->firstOrFail()->absence_episode_id)->toBe($b);
        $writer->revert(episodeId: $a, actorId: $f['teacher']->id);
        expect(Attendance::query()->firstOrFail()->absence_episode_id)->toBe($b);
        $writer->revert(episodeId: $b, actorId: $f['teacher']->id);
        expect(Attendance::query()->count())->toBe(0);
    });
});

it('Attendance keeps manual overrides against every already declared overlapping episode', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $writer = app(AttendanceWriter::class);
        $a = attendanceEpisode($f);
        $b = attendanceEpisode($f);
        $writer->mark(sessionId: $f['session']->id, marks: [new AttendanceInput(studentId: $f['student']->id, status: 'absent')], actorId: $f['teacher']->id);
        $writer->apply(episodeId: $b, actorId: $f['teacher']->id, confirm: true);
        $writer->revert(episodeId: $a, actorId: $f['teacher']->id);
        expect(Attendance::query()->firstOrFail()->status->value)->toBe('absent')
            ->and(Attendance::query()->firstOrFail()->source)->toBe('manual');
    });
});

it('Attendance uses the school local day for an open episode', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-13 15:00:00', 'UTC'));
    $f = JournalFixture::make(conduct: false);
    $f['school']->update(['timezone' => 'Asia/Vladivostok']);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $id = attendanceEpisode(f: $f, endsOn: null);
        expect(Attendance::query()->count())->toBe(1)
            ->and(app(AttendanceWriter::class)->apply(episodeId: $id, actorId: $f['teacher']->id))->toBe(0);
    });
});

it('Attendance only derives group lessons for membership active on the session date', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $groups = [];
        foreach (['own', 'other'] as $name) {
            $group = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['year']->id, 'class_id' => $f['class']->id]);
            $subject = ClassSubject::factory()->create(['school_id' => $f['school']->id, 'class_id' => null, 'group_id' => $group->id, 'teacher_id' => $f['teacher']->id, 'discipline_id' => $f['subject']->discipline_id]);
            $groups[$name] = ClassSession::factory()->create(['school_id' => $f['school']->id, 'class_subject_id' => $subject->id, 'date' => '2026-09-14']);
            if ($name === 'own') {
                ClassGroupMember::factory()->create(['school_id' => $f['school']->id, 'group_id' => $group->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-01', 'left_at' => '2026-09-15']);
            }
        }
        attendanceEpisode($f);
        expect(Attendance::query()->where('class_session_id', $groups['own']->id)->count())->toBe(1)
            ->and(Attendance::query()->where('class_session_id', $groups['other']->id)->count())->toBe(0);
    });
});

it('Attendance marks three classmates in one operation and retains a single row per lesson and student', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $marks = [new AttendanceInput(studentId: $f['student']->id, status: 'present')];
        for ($i = 0; $i < 2; $i++) {
            $student = User::factory()->create();
            EnrollmentFixture::run(operation: function () use ($student, $f): void {
                SchoolEnrollment::factory()->create(['school_id' => $f['school']->id, 'student_id' => $student->id, 'enrolled_at' => '2026-09-01']);
                StudentEnrollment::factory()->create(['school_id' => $f['school']->id, 'student_id' => $student->id, 'class_id' => $f['class']->id, 'enrolled_at' => '2026-09-01']);
            });
            $marks[] = new AttendanceInput(studentId: $student->id, status: 'absent');
        }
        expect(app(AttendanceWriter::class)->mark(sessionId: $f['session']->id, marks: $marks, actorId: $f['teacher']->id))->toBe(3)
            ->and(Attendance::query()->count())->toBe(3);
    });
});

it('Attendance factories persist and reload the episode and its effect under school scope', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $episode = AbsenceEpisode::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'declared_by' => $f['teacher']->id]);
        $effect = AttendanceEpisodeEffect::factory()->create(['school_id' => $f['school']->id, 'episode_id' => $episode->id, 'student_id' => $f['student']->id, 'class_session_id' => $f['session']->id, 'applied_by' => $f['teacher']->id]);
        expect(AbsenceEpisode::query()->findOrFail($episode->id)->student_id)->toBe($f['student']->id)
            ->and(AttendanceEpisodeEffect::query()->findOrFail($effect->id)->episode_id)->toBe($episode->id);
    });
});
