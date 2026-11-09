<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Detectors\AiConfirmedMarkDetector;
use Journal\Domain\Models\Mark;
use Journal\Tests\Feature\Marks\JournalFixture;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 1/5', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        $fixture = JournalFixture::make();

        JournalFixture::run(fixture: $fixture, operation: function (): void {
            expect(app(AiConfirmedMarkDetector::class)->markIds())->toBe([]);
        });
    });

    it('detector returns ai_confirmed marks without attested tasks', function (): void {
        $fixture = JournalFixture::make();

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
            $task = aiCreateTask(schoolId: $fixture['school']->id, attributes: [
                'status' => AiTaskStatus::AwaitingConfirmation->value,
            ]);
            $mark = Mark::withoutEvents(fn () => Mark::factory()->create([
                'school_id' => $fixture['school']->id,
                'student_id' => $fixture['student']->id,
                'class_subject_id' => $fixture['subject']->id,
                'class_session_id' => $fixture['session']->id,
                'term_id' => $fixture['term']->id,
                'scale_id' => $fixture['scale']->id,
                'source' => 'ai_confirmed',
                'ai_task_id' => $task->id,
            ]));

            expect(app(AiConfirmedMarkDetector::class)->markIds())->toBe([$mark->id]);
        });
    });

    it('rejects inserting ai_confirmed marks for unattested tasks', function (): void {
        $fixture = JournalFixture::make();

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
            expect(fn () => app(MarkWriter::class)->recordAiConfirmed(
                input: JournalFixture::input(fixture: $fixture, value: '5'),
                actorId: $fixture['teacher']->id,
                aiTaskId: (string) str()->uuid7(),
            ))->toThrow(JournalException::class);
        });
    });
});
