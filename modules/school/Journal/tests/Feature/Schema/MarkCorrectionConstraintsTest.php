<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Domain\Models\Mark;
use Journal\Tests\Feature\Marks\JournalFixture;

it('allows terminal corrections but rejects duplicate roots including a null term', function (string $kind): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f, $kind): void {
        $attributes = ['school_id' => $f['school']->id, 'student_id' => $f['student']->id,
            'class_subject_id' => $f['subject']->id, 'scale_id' => $f['scale']->id,
            'graded_by' => $f['teacher']->id, 'mark_kind' => $kind,
            'term_id' => $kind === 'term' ? $f['term']->id : null,
            'academic_year_id' => $kind === 'term' ? null : $f['term']->academic_year_id];
        $root = Mark::factory()->create($attributes);
        $second = Mark::factory()->create([...$attributes, 'corrects_mark_id' => $root->id]);
        Mark::factory()->create([...$attributes, 'corrects_mark_id' => $second->id]);
        expect(Mark::query()->count())->toBe(3);
        try {
            DB::transaction(fn () => Mark::factory()->create($attributes));
            test()->fail('A terminal slot must have one root.');
        } catch (QueryException $e) {
            expect($e->getCode())
                ->toBe('23505')
                ->and($e->getMessage())
                ->toContain($kind === 'term' ? 'jrn_marks_term_root_uniq' : 'jrn_marks_year_exam_root_uniq');
        }
    });
})->with(['term', 'year', 'exam']);

it('rejects a self-correction at the PostgreSQL boundary', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $id = (string) Str::uuid7();
        try {
            DB::transaction(fn () => Mark::factory()->create(['id' => $id, 'corrects_mark_id' => $id,
                'school_id' => $f['school']->id, 'student_id' => $f['student']->id,
                'class_subject_id' => $f['subject']->id, 'scale_id' => $f['scale']->id,
                'graded_by' => $f['teacher']->id]));
            test()->fail('A mark must not correct itself.');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('jrn_marks_no_self_correction');
        }
    });
});
