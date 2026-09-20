<?php

declare(strict_types=1);

namespace Tests\Feature\Journal\Homework;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use Symfony\Component\Process\Process;
use Tests\Feature\Journal\Marks\JournalFixture;
use Tests\TestCase;

final class HomeworkAiCheckConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
        $this->seed([
            SetScopeLevelsSeeder::class,
            SchoolOrgScopeLevelsSeeder::class,
            SetDefinitionsSeeder::class,
            AiAgentsSeeder::class,
        ]);
        app(EnsureTaskPartitions::class)->execute();
        config(['aicore.llm.driver' => 'fake']);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();

        parent::tearDown();
    }

    public function test_confirm_and_reject_race_leaves_one_consistent_outcome(): void
    {
        $fixture = JournalFixture::make(conduct: true);
        $assignmentId = JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): string {
            $assignment = app(AssignmentWriter::class)->issue(input: new AssignmentInput(
                classSubjectId: $fixture['subject']->id,
                source: 'teacher',
                description: 'Конкурентное подтверждение.',
                classId: $fixture['class']->id,
            ), actorId: $fixture['teacher']->id);

            return $assignment->id;
        });
        $submission = JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $assignmentId): Submission {
            app(SettingsPort::class)->put(
                key: 'ai.homework_check_mode',
                level: 'class_subject',
                scopeId: $fixture['subject']->id,
                value: 'auto_on_submit',
            );
            $row = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
            app(SubmissionWriter::class)->submit(
                submissionId: $row->id,
                studentId: $fixture['student']->id,
                contentText: 'Ответ ученика',
            );

            return Submission::query()->findOrFail($row->id);
        });

        $this->assertSame('ai_checked', $submission->status->value);
        $this->assertNotNull($submission->ai_task_id);

        $barrier = storage_path('framework/testing/homework-ai-'.(string) Str::uuid());
        mkdir($barrier, recursive: true);
        $configPath = $barrier.'/config.json';
        file_put_contents($configPath, json_encode([
            'submission_id' => $submission->id,
            'school_id' => $fixture['school']->id,
            'teacher_id' => $fixture['teacher']->id,
            'barrier' => $barrier,
        ], JSON_THROW_ON_ERROR));

        $worker = base_path('tests/Feature/Journal/Homework/Fixtures/homework-ai-check-worker.php');
        $env = [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => 'edufy_test',
            'FILESYSTEM_DISK' => 'testing',
        ];

        $operations = ['confirm', 'reject'];
        $processes = [];
        foreach ($operations as $index => $operation) {
            $slot = (string) ($index + 1);
            $process = new Process([PHP_BINARY, $worker, $configPath, $slot, $operation], base_path(), $env, null, 60);
            $process->start();
            $processes[$operation] = $process;
        }

        $deadline = microtime(true) + 20;
        foreach (array_values($operations) as $index => $operation) {
            $slot = (string) ($index + 1);
            $process = $processes[$operation];
            while (! is_file($barrier.'/ready-'.$slot)) {
                if (! $process->isRunning() || microtime(true) > $deadline) {
                    self::fail('Homework AI worker '.$operation.' did not reach the barrier: '.$process->getErrorOutput().$process->getOutput());
                }
                usleep(20_000);
            }
        }
        file_put_contents($barrier.'/release', '1');

        $results = [];
        foreach ($processes as $operation => $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $results[$operation] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        $okCount = collect($results)->where('result', 'ok')->count();
        self::assertSame(1, $okCount, json_encode($results, JSON_THROW_ON_ERROR));

        JournalFixture::run(fixture: $fixture, operation: function () use ($submission): void {
            $fresh = Submission::query()->findOrFail($submission->id);
            $task = AiTask::query()->findOrFail($submission->ai_task_id);
            $marks = Mark::query()->where('submission_id', $submission->id)->get();

            if ($fresh->status->value === 'returned') {
                self::assertSame(AiTaskStatus::Completed, $task->status);
                self::assertSame($submission->ai_task_id, $fresh->ai_task_id);
                self::assertCount(1, $marks);
                self::assertSame('ai_confirmed', $marks->first()->source->value);

                return;
            }

            self::assertSame('teacher_reviewed', $fresh->status->value);
            self::assertSame(AiTaskStatus::Rejected, $task->status);
            self::assertNull($fresh->ai_task_id);
            self::assertCount(0, $marks);
        });

        foreach (glob($barrier.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($barrier);
    }
}
