<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    app(TenantContext::class)->runFor(TenantKey::platform(), operation: fn () => $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]));
});

it('Inv21 and Inv24 finalizes only after a human call, publishes an outbox event and never recalculates the closed term', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        app(MarkWriter::class)->record(input: JournalFixture::input(fixture: $f, value: '4'), actorId: $f['teacher']->id);
        $finalizer = app(TermMarkFinalizer::class);

        expect(fn () => $finalizer->finalize(studentId: $f['student']->id, termId: $f['term']->id, classSubjectIds: [$f['subject']->id], actorId: $f['teacher']->id))->toThrow(JournalException::class);
        $result = $finalizer->finalize(studentId: $f['student']->id, termId: $f['term']->id, classSubjectIds: [$f['subject']->id], actorId: $f['teacher']->id, confirmed: true);
        $term = Mark::query()->findOrFail($result[$f['subject']->id]->id);

        expect($term->value)->toBe('4')->and($term->numeric_value)->toBe('4.00')
            ->and(DomainEventOutbox::query()->where(column: 'name', operator: '=', value: 'journal.term.finalized')->count())->toBe(1);
        app(MarkWriter::class)->record(input: new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'current', value: '5', scaleId: $f['scale']->id, termId: $f['term']->id), actorId: $f['teacher']->id);

        expect(Mark::query()->findOrFail($term->id)->value)->toBe('4')
            ->and(fn () => $finalizer->finalize(studentId: $f['student']->id, termId: $f['term']->id, classSubjectIds: [$f['subject']->id], actorId: $f['teacher']->id, confirmed: true))->toThrow(JournalException::class);
        $corrected = $finalizer->correct(markId: $term->id, value: '5', actorId: $f['teacher']->id);

        expect($corrected->rootId)->toBe($term->id)->and(Mark::query()->findOrFail($corrected->id)->value)->toBe('5');
    });
});

it('writes an explicit n/a terminal mark when there are no inputs', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $result = app(TermMarkFinalizer::class)->finalize(studentId: $f['student']->id, termId: $f['term']->id, classSubjectIds: [$f['subject']->id], actorId: $f['teacher']->id, confirmed: true);
        $term = Mark::query()->findOrFail($result[$f['subject']->id]->id);

        expect($term->value)->toBe('н/а')->and($term->numeric_value)->toBeNull()->and($term->graded_by)->toBe($f['teacher']->id);
    });
});

it('applies the configured retake rule at the class-subject scope', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = Assignment::factory()->create(['school_id' => $f['school']->id, 'created_by' => $f['teacher']->id, 'class_id' => $f['class']->id, 'student_id' => null, 'discipline_id' => $f['subject']->discipline_id]);
        $first = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'attempt' => 1]);
        $second = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'attempt' => 2]);
        foreach ([[$first, '5'], [$second, '3']] as [$submission, $value]) {
            Mark::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id, 'assignment_id' => $assignment->id, 'submission_id' => $submission->id, 'term_id' => $f['term']->id, 'mark_kind' => 'homework', 'value' => $value, 'numeric_value' => $value, 'scale_id' => $f['scale']->id, 'graded_by' => $f['teacher']->id]);
        }
        $settings = app(SettingsPort::class);
        $settings->put(key: 'jrn.retake_counting_rule', level: 'class_subject', scopeId: $f['subject']->id, value: 'latest_attempt');
        expect(app(TermMarkFinalizer::class)->preview(studentId: $f['student']->id, termId: $f['term']->id, classSubjectIds: [$f['subject']->id], actorId: $f['teacher']->id)[$f['subject']->id]->value)->toBe('3');
        $settings->put(key: 'jrn.retake_counting_rule', level: 'class_subject', scopeId: $f['subject']->id, value: 'best_attempt');
        expect(app(TermMarkFinalizer::class)->preview(studentId: $f['student']->id, termId: $f['term']->id, classSubjectIds: [$f['subject']->id], actorId: $f['teacher']->id)[$f['subject']->id]->value)->toBe('5');
        $settings->put(key: 'jrn.retake_counting_rule', level: 'class_subject', scopeId: $f['subject']->id, value: 'average_attempts');
        expect(app(TermMarkFinalizer::class)->preview(studentId: $f['student']->id, termId: $f['term']->id, classSubjectIds: [$f['subject']->id], actorId: $f['teacher']->id)[$f['subject']->id]->value)->toBe('4');
    });
});
