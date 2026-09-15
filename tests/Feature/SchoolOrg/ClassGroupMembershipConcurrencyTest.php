<?php

declare(strict_types=1);

namespace Tests\Feature\SchoolOrg;

use Contingent\Contracts\ClassGroupMembershipProcess;
use Contingent\Contracts\EnrollmentService;
use Contingent\Domain\Models\SchoolStaff;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ClassGroupMembershipConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_competing_assignments_to_different_groups_of_one_kind_have_one_winner(): void
    {
        $school = School::factory()->create();
        $actor = User::factory()->create();
        $student = User::factory()->create();
        $class = app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $actor): SchoolClass {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $actor->id, 'position' => 'admin']);
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);

            return SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        });
        app(SchoolContextResolver::class)->runForSchool(userId: $actor->id, schoolId: $school->id, operation: fn () => app(EnrollmentService::class)->activate(studentId: $student->id, schoolId: $school->id, educationForm: 'full_time', enrolledAt: '2026-09-01', actorId: $actor->id, classId: $class->id));
        $groups = app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: fn (): array => [
            ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $class->academic_year_id, 'class_id' => $class->id, 'kind' => 'language']),
            ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $class->academic_year_id, 'class_id' => $class->id, 'kind' => 'language']),
        ]);
        $barrier = storage_path('framework/testing/class-group-membership-'.Str::uuid());
        $fixture = $barrier.'.json';
        file_put_contents($fixture, json_encode([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'student_id' => $student->id,
            'actor_id' => $actor->id,
            'first_group_id' => $groups[0]->id,
            'second_group_id' => $groups[1]->id,
            'barrier' => $barrier,
        ], JSON_THROW_ON_ERROR));
        $worker = base_path('tests/Feature/SchoolOrg/Fixtures/class-group-membership-worker.php');
        $first = new Process([PHP_BINARY, $worker, $fixture, 'first'], base_path(), timeout: 25);
        $second = new Process([PHP_BINARY, $worker, $fixture, 'second'], base_path(), timeout: 25);

        try {
            $first->start();
            $this->await(fn (): bool => is_file($barrier.'.ready'), $first);
            $second->start();
            $this->await(fn (): bool => DB::selectOne("SELECT count(*) AS count FROM pg_stat_activity WHERE application_name = 'edufy-class-group-second' AND wait_event_type = 'Lock'")->count > 0, $second);
            touch($barrier.'.release');
            $first->wait();
            $second->wait();

            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
            $this->assertSame('assigned', json_decode($first->getOutput(), true, flags: JSON_THROW_ON_ERROR)['result']);
            $this->assertSame('rejected', json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR)['result']);
            app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: fn () => $this->assertSame(1, ClassGroupMember::query()->where('student_id', $student->id)->whereNull('left_at')->count()));
        } finally {
            $first->stop();
            $second->stop();
            foreach (glob($barrier.'.*') as $path) {
                unlink($path);
            }
        }
    }

    private function await(callable $condition, Process $process): void
    {
        $deadline = microtime(true) + 10;
        while (! $condition()) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $this->fail('Class group membership barrier failed: '.$process->getErrorOutput().$process->getOutput());
            }

            usleep(20_000);
        }
    }
}
