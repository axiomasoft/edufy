<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class Fsm21ComplaintTest extends TestCase
{
    use RefreshDatabase;

    private string $school;

    private string $teacher;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create()->id;
        $this->teacher = User::factory()->create()->id;
        $this->reviewer = User::factory()->create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
            SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->teacher, 'is_active' => true]);
            SchoolStaff::factory()->create(['school_id' => $this->school, 'user_id' => $this->reviewer, 'position' => 'admin', 'is_active' => true]);
        });
    }

    public function test_complaint_happy_path_to_resolved_without_sanction(): void
    {
        $this->inSchool(function (): void {
            $id = app(ComplaintProcess::class)->report(payload: ['school_id' => $this->school, 'reportable_type' => 'users', 'reportable_id' => $this->teacher, 'reason' => 'other'], actorId: $this->reviewer);
            self::assertSame('in_review', $this->fire('sanctions.take_in_review', $id));
            self::assertSame('resolved', $this->fire('sanctions.resolve_no_sanction', $id));
            self::assertSame(ReportStatus::Resolved, Report::query()->findOrFail($id)->status);
        });
    }

    public function test_non_teacher_target_is_rejected_by_guard(): void
    {
        $this->inSchool(function (): void {
            $this->rejected(fn () => app(ComplaintProcess::class)->report(payload: ['school_id' => $this->school, 'reportable_type' => 'users', 'reportable_id' => User::factory()->create()->id, 'reason' => 'other'], actorId: $this->reviewer));
        });
    }

    private function inSchool(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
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
