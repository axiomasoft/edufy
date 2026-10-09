<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Journal\Contracts\AbsenceInput;
use Journal\Contracts\AttendanceWriter;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Calculation\TermMarkCalculator;
use Journal\Domain\Detectors\AiConfirmedMarkDetector;
use Journal\Domain\Detectors\AttendanceEpisodeDriftDetector;
use Journal\Domain\Detectors\CorrectionChainBranchDetector;
use Journal\Domain\Detectors\FinalizedTermInputDriftDetector;
use Journal\Domain\Detectors\MarkScaleMismatchDetector;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use Journal\Tests\Feature\Marks\JournalFixture;

require_once dirname(__DIR__, 6).'/modules/ai/AiCore/tests/Feature/Lifecycle/support.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class]);
    foreach ([
        ['jrn.term_mark_finalization_mode', 'enum', 'teacher_confirm', ['enum' => ['teacher_confirm', 'auto_publish']]],
        ['jrn.retake_counting_rule', 'enum', 'latest_attempt', ['enum' => ['latest_attempt', 'best_attempt', 'average_attempts']]],
        ['jrn.term_calculation_weighting', 'enum', 'mark_and_category_weight', ['enum' => ['mark_and_category_weight', 'category_weight_only', 'simple_average']]],
        ['jrn.grade_rounding_mode', 'enum', 'round_half_up', ['enum' => ['round_half_up', 'round_half_even', 'truncate']]],
        ['jrn.pass_fail_term_rule', 'enum', 'all_pass_required', ['enum' => ['all_pass_required', 'majority_pass']]],
    ] as [$key, $type, $default, $constraints]) {
        SetDefinition::query()->firstOrCreate(['key' => $key], ['category' => 'journal', 'value_type' => $type, 'default_value' => $default, 'constraints' => $constraints, 'scope_levels' => ['school'], 'description' => 'Инвариантная фикстура P4.6', 'is_active' => true]);
    }
});

it('Inv19 detector returns a forked correction-chain root but not independent lesson marks', function (): void {
    $fixture = JournalFixture::make();

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $writer = app(MarkWriter::class);
        $root = $writer->record(input: JournalFixture::input($fixture), actorId: $fixture['teacher']->id);
        $independent = $writer->record(input: JournalFixture::input(fixture: $fixture, value: '5'), actorId: $fixture['teacher']->id);

        $connection = DB::connection();
        $connection->beginTransaction();
        try {
            DB::statement('DROP INDEX jrn_marks_corrects_mark_uniq');
            foreach (['4', '5'] as $value) {
                Mark::factory()->create([
                    'id' => (string) str()->uuid7(),
                    'school_id' => $fixture['school']->id,
                    'student_id' => $fixture['student']->id,
                    'class_subject_id' => $fixture['subject']->id,
                    'class_session_id' => $fixture['session']->id,
                    'assignment_id' => null,
                    'submission_id' => null,
                    'term_id' => $fixture['term']->id,
                    'mark_kind' => 'current',
                    'value' => $value,
                    'numeric_value' => $value,
                    'scale_id' => $fixture['scale']->id,
                    'category_id' => null,
                    'weight' => 1,
                    'comment' => null,
                    'graded_by' => $fixture['teacher']->id,
                    'source' => 'manual',
                    'ai_task_id' => null,
                    'corrects_mark_id' => $root->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            expect(app(CorrectionChainBranchDetector::class)->rootIds())->toBe([$root->id])
                ->not->toContain($independent->id);
        } finally {
            $connection->rollBack();
        }
    });
});

it('Inv20 and Inv22 detectors return explicitly corrupted mark rows', function (): void {
    $fixture = JournalFixture::make();

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        seedAiTaskLifecycle();
        $otherScale = GradeScale::factory()->create(['school_id' => $fixture['school']->id]);
        $task = aiCreateTask(schoolId: $fixture['school']->id, attributes: ['status' => AiTaskStatus::AwaitingConfirmation->value]);
        $mark = Mark::withoutEvents(fn () => Mark::factory()->create([
            'school_id' => $fixture['school']->id,
            'student_id' => $fixture['student']->id,
            'class_subject_id' => $fixture['subject']->id,
            'class_session_id' => $fixture['session']->id,
            'term_id' => $fixture['term']->id,
            'scale_id' => $otherScale->id,
            'source' => 'ai_confirmed',
            'ai_task_id' => $task->id,
        ]));

        expect(app(MarkScaleMismatchDetector::class)->markIds())->toBe([$mark->id])
            ->and(app(AiConfirmedMarkDetector::class)->markIds())->toBe([$mark->id]);
    });
});

it('Inv22 branches by every supported scale type and blocks an unmapped letter scale', function (): void {
    $fixture = JournalFixture::make();

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $calculator = app(TermMarkCalculator::class);
        $marks = [['value' => '4', 'numeric_value' => '4.00', 'weight' => 1, 'category_weight' => null]];
        $numeric = GradeScale::factory()->create(['school_id' => $fixture['school']->id, 'scale_type' => 'numeric_5']);
        $percent = GradeScale::factory()->create(['school_id' => $fixture['school']->id, 'scale_type' => 'percent']);
        $passFail = GradeScale::factory()->create(['school_id' => $fixture['school']->id, 'scale_type' => 'pass_fail', 'config' => ['pass_value' => 'зачёт', 'fail_value' => 'незачёт']]);
        $letter = GradeScale::factory()->create(['school_id' => $fixture['school']->id, 'scale_type' => 'letter', 'config' => []]);

        expect($calculator->term(scale: $numeric, marks: $marks, weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'all_pass_required')->value)->toBe('4')
            ->and($calculator->term(scale: $percent, marks: $marks, weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'all_pass_required')->value)->toBe('4')
            ->and($calculator->term(scale: $passFail, marks: [['value' => 'зачёт', 'numeric_value' => null, 'weight' => 1, 'category_weight' => null]], weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'all_pass_required')->value)->toBe('зачёт')
            ->and($calculator->term(scale: $letter, marks: $marks, weighting: 'simple_average', rounding: 'round_half_up', passFailRule: 'all_pass_required')->requiresManualInput)->toBeTrue();
    });
});

it('Inv24 detector returns a finalized term whose input set was changed afterwards', function (): void {
    $fixture = JournalFixture::make();

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        app(MarkWriter::class)->record(input: JournalFixture::input(fixture: $fixture, value: '4'), actorId: $fixture['teacher']->id);
        $finalized = app(TermMarkFinalizer::class)->finalize(studentId: $fixture['student']->id, termId: $fixture['term']->id, classSubjectIds: [$fixture['subject']->id], actorId: $fixture['teacher']->id, confirmed: true);
        $term = $finalized[$fixture['subject']->id];

        $this->travelTo(now()->addSecond());
        app(MarkWriter::class)->record(input: JournalFixture::input(fixture: $fixture, value: '5'), actorId: $fixture['teacher']->id);

        expect(app(FinalizedTermInputDriftDetector::class)->markIds())->toBe([$term->id]);
    });
});

it('Inv7 attendance detector returns a row moved outside its absence episode', function (): void {
    $fixture = JournalFixture::make(conduct: false);

    JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
        $writer = app(AttendanceWriter::class);
        $episodeId = $writer->declare(
            input: new AbsenceInput(studentId: $fixture['student']->id, startsOn: '2026-09-14', endsOn: '2026-09-14', reason: 'sick'),
            actorId: $fixture['teacher']->id,
        );
        $writer->apply(episodeId: $episodeId, actorId: $fixture['teacher']->id, confirm: true);
        $attendanceId = Attendance::query()->where('absence_episode_id', $episodeId)->value('id');

        Attendance::query()->where('id', $attendanceId)->update(['date' => '2026-09-15']);

        expect(app(AttendanceEpisodeDriftDetector::class)->attendanceIds())->toBe([$attendanceId]);
    });
});
