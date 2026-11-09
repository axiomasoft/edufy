<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Support\Str;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Infrastructure\Clients\Ai\HttpAgentRuns;
use Journal\Tests\Feature\Marks\JournalFixture;

beforeEach(function (): void {
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $catalog = new ContractCatalog(journalAssessmentContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'ai', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/journal-assessment-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($catalog, $this->double->endpoint(), ['connect' => 0.4, 'default' => 0.4, 'sensitive' => 0.4]);
});

afterEach(function (): void {
    $this->double?->stop();
});

it('reads the proposal and does not write a mark from ai.runs.decide or from ConfirmAiCheck', function (): void {
    $fixture = JournalFixture::make();
    JournalFixture::run($fixture, function () use ($fixture): void {
        [$submission, $task] = journalAssessmentSubmission($fixture);
        journalAssessmentPlan($task, 'success');
        [$reader, $confirmation] = journalAssessmentPorts($fixture['school']->id, $task);
        $output = $reader->output($task);

        expect($reader->isAwaitingConfirmation($task))->toBeTrue()
            ->and($output['preview']['ai_suggested_value'] ?? null)->toBe('5');
        $confirmation->confirm($task, $fixture['teacher']->id);
        expect(Mark::query()->count())->toBe(0);

        expect(fn () => app(ConfirmAiCheck::class)->confirm($submission->id, $fixture['teacher']->id, '4', 'Почти верно.'))
            ->toThrow(CapabilityUnavailable::class);
        $fresh = $submission->fresh();
        expect(Mark::query()->count())->toBe(0)
            ->and($fresh->status->value)->toBe('ai_checked')
            ->and($fresh->ai_suggested_value)->toBe('5')
            ->and($fresh->mark_id)->toBeNull()
            ->and($reader->output($task))->toBe($output);
    });
});

it('does not write a mark when the proposal read times out or the owner is unavailable', function (string $scenario): void {
    $fixture = JournalFixture::make();
    JournalFixture::run($fixture, function () use ($fixture, $scenario): void {
        [$submission, $task] = journalAssessmentSubmission($fixture);
        journalAssessmentPlan($task, $scenario);
        [$reader] = journalAssessmentPorts($fixture['school']->id, $task);

        expect(fn () => $reader->isAwaitingConfirmation($task))->toThrow(CapabilityUnavailable::class);
        expect(fn () => app(ConfirmAiCheck::class)->confirm($submission->id, $fixture['teacher']->id, '4'))
            ->toThrow(CapabilityUnavailable::class);
        expect(Mark::query()->count())->toBe(0)
            ->and($submission->fresh()->status->value)->toBe('ai_checked')
            ->and($submission->fresh()->ai_task_id)->toBe($task);
    });
})->with(['timeout', 'unavailable']);

it('treats a repeated decide of the same operation as still no journal mark', function (): void {
    $fixture = JournalFixture::make();
    JournalFixture::run($fixture, function () use ($fixture): void {
        [$submission, $task] = journalAssessmentSubmission($fixture);
        journalAssessmentPlan($task, 'success');
        [, $confirmation] = journalAssessmentPorts($fixture['school']->id, $task);

        $confirmation->confirm($task, $fixture['teacher']->id);
        $confirmation->confirm($task, $fixture['teacher']->id);
        expect(fn () => app(ConfirmAiCheck::class)->confirm($submission->id, $fixture['teacher']->id, '4'))
            ->toThrow(CapabilityUnavailable::class);
        expect(Mark::query()->where('submission_id', $submission->id)->count())->toBe(0)
            ->and($submission->fresh()->ai_suggested_value)->toBe('5');
    });
});

function journalAssessmentContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/ai') && is_dir($dir.'/contracts/commerce')) {
            return $dir.'/contracts';
        }
    }

    throw new RuntimeException('contracts/ not found above the test');
}

/** @param array{school: object, teacher: object, student: object, subject: object, session: object, term: object} $fixture
 * @return array{0: Submission, 1: string}
 */
function journalAssessmentSubmission(array $fixture): array
{
    $task = (string) Str::uuid7();
    $assignment = Assignment::factory()->create([
        'school_id' => $fixture['school']->id, 'class_subject_id' => $fixture['subject']->id,
        'class_session_id' => $fixture['session']->id, 'student_id' => $fixture['student']->id,
        'created_by' => $fixture['teacher']->id, 'term_id' => $fixture['term']->id,
    ]);
    $submission = Submission::factory()->create([
        'school_id' => $fixture['school']->id, 'assignment_id' => $assignment->id,
        'student_id' => $fixture['student']->id, 'term_id' => $fixture['term']->id, 'status' => 'ai_checked',
        'ai_task_id' => $task, 'ai_feedback' => [['task' => 1, 'comment' => 'Верное решение.']],
        'ai_suggested_value' => '5', 'submitted_at' => now(),
    ])->fresh();

    return [$submission, $task];
}

function journalAssessmentPlan(string $task, string $read): void
{
    $proposal = [
        'task_id' => $task, 'status' => 'awaiting_confirmation', 'awaiting_confirmation' => true,
        'cancellable' => true, 'attested' => false,
        'output' => ['preview' => ['ai_feedback' => [['task' => 1, 'comment' => 'Верное решение.']], 'ai_suggested_value' => '5', 'ai_confidence' => 0.9]],
        'provenance' => null,
    ];
    test()->double->plan([
        'ai.runs.read' => $read === 'success'
            ? ['scenario' => 'success', 'data' => ['runs' => [$proposal]]]
            : ['scenario' => $read],
        'ai.runs.decide' => ['scenario' => 'success', 'data' => ['task_id' => $task, 'status' => 'completed']],
    ]);
}

/** @return array{0: AgentTaskReader, 1: TaskConfirmation} */
function journalAssessmentPorts(string $schoolId, string $task): array
{
    $tenant = app(TenantContext::class);
    $reader = new HttpAgentRuns(test()->client, journalAssessmentContext($schoolId, 'runs.read'), $tenant);
    $confirmation = new HttpAgentRuns(test()->client, journalAssessmentContext($schoolId, 'runs.decide'), $tenant);
    app()->instance(AgentTaskReader::class, $reader);
    app()->instance(TaskConfirmation::class, $confirmation);

    return [$reader, $confirmation];
}

function journalAssessmentContext(string $schoolId, string $purpose): CallContext
{
    return new CallContext((string) Str::uuid7(), (string) Str::uuid7(), [
        'type' => 'school', 'owner' => 'ai', 'id' => $schoolId, 'purpose' => $purpose,
    ], 'actor-credential');
}
