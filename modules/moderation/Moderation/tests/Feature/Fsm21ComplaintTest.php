<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/** C5.1: SchoolStaff rows are the scripted School owner (staff directory); assertions unchanged. */
final class Fsm21ComplaintTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    private string $schoolId;

    private string $teacher;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installCanonicalReferenceStub();
        $this->scriptOwners();
        $this->schoolId = $this->uuid();
        $this->teacher = $this->uuid();
        $this->reviewer = $this->uuid();
        $this->school->addStaff($this->schoolId, $this->teacher)->addReviewer($this->schoolId, $this->reviewer);
        $this->policy('school', $this->schoolId);
    }

    public function test_complaint_happy_path_to_resolved_without_sanction(): void
    {
        $this->inSchool($this->schoolId, function (): void {
            $id = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolId, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->reviewer);
            self::assertSame('in_review', $this->fire('sanctions.take_in_review', $id));
            self::assertSame('resolved', $this->fire('sanctions.resolve_no_sanction', $id));
            self::assertSame(ReportStatus::Resolved, Report::query()->findOrFail($id)->status);
        });
    }

    public function test_non_teacher_target_is_rejected_by_guard(): void
    {
        $this->inSchool($this->schoolId, function (): void {
            $this->rejected(fn () => app(ComplaintProcess::class)->report(payload: ['school_id' => $this->schoolId, 'reportable_type' => 'users', 'reportable_id' => $this->uuid(), 'reason' => 'other'], actorId: $this->reviewer));
        });
    }

    private function fire(string $edge, string $id): string
    {
        return app(ComplaintProcess::class)->fire(edge: $edge, reportId: $id, payload: [], actorId: $this->reviewer);
    }

    private function rejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected guard/policy rejection.');
        } catch (LogicException $exception) {
            self::assertNotSame('', $exception->getMessage());

            return;
        }

        self::fail('Expected guard/policy rejection.');
    }
}
