<?php

declare(strict_types=1);

use Journal\Contracts\FinalMarkInput;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Models\Mark;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\ClassSubject;
use Tests\Feature\Journal\Marks\JournalFixture;

it('rejects an ambiguous applicable period instead of selecting the first one', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        AcademicTerm::factory()->create([
            'school_id' => $f['school']->id,
            'academic_year_id' => $f['year']->id,
            'term_type' => 'quarter',
            'number' => 2,
            'starts_on' => $f['term']->starts_on,
            'ends_on' => $f['term']->ends_on,
        ]);

        expect(fn () => app(MarkWriter::class)->record(
            input: JournalFixture::input(fixture: $f),
            actorId: $f['teacher']->id,
        ))->toThrow(JournalException::class, 'ровно один применимый учебный период');
    });
});

it('rejects a mixed teacher batch atomically instead of filtering foreign teaching', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        app(MarkWriter::class)->record(input: JournalFixture::input(fixture: $f, value: '4'), actorId: $f['teacher']->id);
        $foreign = ClassSubject::factory()->create([
            'school_id' => $f['school']->id,
            'class_id' => $f['class']->id,
            'group_id' => null,
            'teacher_id' => $f['parent']->id,
            'scale_id' => $f['scale']->id,
            'discipline_id' => $f['subject']->discipline_id,
        ]);

        expect(fn () => app(TermMarkFinalizer::class)->finalize(
            studentId: $f['student']->id,
            termId: $f['term']->id,
            classSubjectIds: [$f['subject']->id, $foreign->id],
            actorId: $f['teacher']->id,
            confirmed: true,
        ))->toThrow(JournalException::class);
        expect(Mark::query()->where(column: 'mark_kind', operator: '=', value: 'term')->count())->toBe(0);
    });
});

it('writes year and exam roots against the explicit academic-year carrier and preserves it on correction', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $secondTerm = AcademicTerm::factory()->create([
            'school_id' => $f['school']->id,
            'academic_year_id' => $f['year']->id,
            'term_type' => 'quarter',
            'number' => 2,
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-12-31',
        ]);
        foreach ([[$f['term']->id, '4'], [$secondTerm->id, '5']] as [$termId, $value]) {
            Mark::factory()->create([
                'school_id' => $f['school']->id,
                'student_id' => $f['student']->id,
                'class_subject_id' => $f['subject']->id,
                'term_id' => $termId,
                'mark_kind' => 'term',
                'value' => $value,
                'numeric_value' => $value,
                'scale_id' => $f['scale']->id,
                'graded_by' => $f['teacher']->id,
            ]);
        }
        $finalizer = app(TermMarkFinalizer::class);
        $exam = $finalizer->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'exam',
            actorId: $f['teacher']->id,
            confirmed: true,
            manualValue: '4',
        ));
        $year = $finalizer->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'year',
            actorId: $f['teacher']->id,
            confirmed: true,
            termIds: [$f['term']->id, $secondTerm->id],
            examMarkId: $exam->id,
        ));
        $corrected = $finalizer->correct(markId: $year->id, value: '5', actorId: $f['teacher']->id);

        expect(Mark::query()->findOrFail($year->id)->academic_year_id)->toBe($f['year']->id)
            ->and(Mark::query()->findOrFail($corrected->id)->academic_year_id)->toBe($f['year']->id)
            ->and(Mark::query()->findOrFail($exam->id)->term_id)->toBeNull();
    });
});
