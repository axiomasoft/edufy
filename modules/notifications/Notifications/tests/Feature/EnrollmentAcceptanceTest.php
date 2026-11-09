<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Contingent\Contracts\ExpulsionProcess;
use Contingent\Contracts\PromotionProcess;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Journal\Domain\Models\AcademicDebt;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\OutboxRelay;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\SchoolClass;
use Showcase\Contracts\ShowcaseWriter;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Site;
use Tests\Support\EnrollmentOrderFixture;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;
use Tests\TestCase;

require_once dirname(__DIR__, 5).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

final class EnrollmentAcceptanceTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
    }

    public function test_fsm01_ac1_real_activation_delivers_to_the_linked_parent_after_commit(): void
    {
        $fixture = enrollmentFixture();
        $this->enableInAppOnly($fixture['student']);
        $this->enableInAppOnly($fixture['actor']);
        $parent = $this->parentFor($fixture['student']);
        $foreignParent = User::factory()->create();
        $tenant = app(TenantContext::class);
        $tenant->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $parent, $foreignParent): void {
            $site = Site::factory()->create(['school_id' => $fixture['school']->id, 'is_published' => true, 'published_at' => now()]);
            $writer = app(ShowcaseWriter::class);
            $requestId = $writer->submitRequest(
                siteId: $site->id, parentName: 'Linked parent', phone: '+79990001122',
                studentUserId: $fixture['student']->id, actorId: $parent->id,
            );
            $writer->takeInReview(requestId: $requestId, actorId: $fixture['actor']->id, childGrade: 5);
            $writer->approve(requestId: $requestId, actorId: $fixture['actor']->id);
            $order = EnrollmentOrder::factory()->create(['school_id' => $fixture['school']->id, 'signed_by' => $fixture['actor']->id]);
            $writer->activate(
                requestId: $requestId, studentId: $fixture['student']->id, educationForm: 'full_time',
                enrolledAt: now()->toDateString(), actorId: $fixture['actor']->id,
                classId: $fixture['class']->id, entryOrderId: $order->id,
            );
            $request = EnrollmentRequest::query()->findOrFail($requestId);
            $school = SchoolEnrollment::query()->findOrFail($request->enrollment_id);
            $class = StudentEnrollment::query()->where('student_id', $fixture['student']->id)->sole();
            $this->assertSame(EnrollmentRequestStatus::Enrolled, $request->status);
            $this->assertSame('active', $school->status->value);
            $this->assertSame('initial', $school->entry_basis->value);
            $this->assertSame($school->school_id, $class->school_id);
            $this->assertSame($fixture['class']->id, $class->class_id);
            $this->assertTrue($class->is_active);
            $this->assertSame(0, Notification::query()->where('notifiable_id', $parent->id)->count());
            $this->assertSame(1, DomainEventOutbox::query()->where('name', 'contingent.enrollment.activated')->count());

            $this->deliverOutbox();
            $this->assertParentDelivery($parent, 'contingent.enrollment.activated');
            $this->assertSame(0, Notification::query()->where('notifiable_id', $foreignParent->id)->count());
        });
    }

    public function test_fsm04_ac1_parent_requested_expulsion_delivers_and_preserves_the_other_school(): void
    {
        $fixture = enrollmentFixture();
        $this->enableInAppOnly($fixture['student']);
        $this->enableInAppOnly($fixture['actor']);
        $parent = $this->parentFor($fixture['student']);
        $active = activateEnrollmentFixture($fixture);
        $other = enrollmentFixture(student: $fixture['student']);
        $this->enableInAppOnly($other['actor']);
        $parallel = activateEnrollmentFixture($other);
        $tenant = app(TenantContext::class);
        $before = $tenant->runFor(new TenantKey('school', $other['school']->id), fn (): array => [
            SchoolEnrollment::query()->findOrFail($parallel->enrollmentId)->getRawOriginal(),
            StudentEnrollment::query()->findOrFail($parallel->classEnrollmentId)->getRawOriginal(),
        ]);
        $tenant->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $parent, $active): void {
            $process = app(ExpulsionProcess::class);
            $id = $process->request(payload: ['enrollment_id' => $active->enrollmentId, 'basis_hint' => 'parent_decision'], actorId: $parent->id);
            $process->fire(edge: 'expulsion.take_in_review', expulsionId: $id, payload: [], actorId: $fixture['actor']->id);
            $process->fire(edge: 'expulsion.approve', expulsionId: $id, payload: [], actorId: $fixture['actor']->id);
            $process->fire(
                edge: 'expulsion.finalize', expulsionId: $id,
                payload: EnrollmentOrderFixture::payload(['left_at' => now()->toDateString()], edge: 'expulsion.finalize', subjectId: $id),
                actorId: $fixture['actor']->id,
            );
            $school = SchoolEnrollment::query()->findOrFail($active->enrollmentId);
            $class = StudentEnrollment::query()->findOrFail($active->classEnrollmentId);
            $this->assertSame('left', $school->status->value);
            $this->assertSame('parent_decision', $school->exit_basis?->value);
            $this->assertFalse($class->is_active);
            $this->assertSame('withdrawal', $class->left_reason?->value);

            $this->deliverOutbox();
            $this->assertParentDelivery($parent, 'contingent.school_enrollment.closed');
        });
        $tenant->runFor(new TenantKey('school', $other['school']->id), function () use ($parallel, $before): void {
            $this->assertSame($before, [
                SchoolEnrollment::query()->findOrFail($parallel->enrollmentId)->getRawOriginal(),
                StudentEnrollment::query()->findOrFail($parallel->classEnrollmentId)->getRawOriginal(),
            ]);
        });
    }

    public function test_fsm09_ac7_conditional_promotion_delivers_the_real_debt_deadline(): void
    {
        $fixture = enrollmentFixture();
        $this->enableInAppOnly($fixture['student']);
        $this->enableInAppOnly($fixture['actor']);
        $parent = $this->parentFor($fixture['student']);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => $fixture['class']->update(['grade' => 7]));
        $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $parent, $active): void {
            $year = AcademicYear::factory()->create(['school_id' => $fixture['school']->id, 'name' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-05-31', 'is_current' => false]);
            $next = SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $year->id, 'grade' => $fixture['class']->grade + 1]);
            $subject = ClassSubject::factory()->create(['school_id' => $fixture['school']->id, 'class_id' => $fixture['class']->id, 'group_id' => null, 'discipline_id' => Discipline::factory()]);
            AcademicDebt::factory()->create(['school_id' => $fixture['school']->id, 'student_id' => $fixture['student']->id, 'academic_year_id' => $fixture['class']->academic_year_id, 'class_subject_id' => $subject->id, 'created_by' => $fixture['actor']->id, 'deadline_on' => '2027-10-15']);
            $state = app(PromotionProcess::class)->fire(edge: 'promotion.promote_conditionally', classEnrollmentId: $active->classEnrollmentId ?? throw new \LogicException('Class enrollment expected.'), payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01', 'next_class_id' => $next->id], edge: 'promotion.promote_conditionally', subjectId: null), actorId: $fixture['actor']->id);
            $this->assertSame('promoted_conditionally', $state);
            $source = StudentEnrollment::query()->findOrFail($active->classEnrollmentId);
            $this->assertSame('2027-06-01', $source->left_at?->toDateString());
            $this->assertNotNull($source->exit_order_id);
            $target = StudentEnrollment::query()->where('class_id', $next->id)->sole();
            $this->assertSame(8, $next->grade);
            $this->assertTrue($target->conditional_promotion);
            $this->assertNotNull($target->entry_order_id);
            $this->assertSame('active', SchoolEnrollment::query()->findOrFail($active->enrollmentId)->status->value);
            $event = DomainEventOutbox::query()->where('name', 'contingent.promotion.applied')->sole();
            $this->assertSame('2027-10-15', $event->payload['deadline_on']);
            $this->deliverOutbox();
            $this->assertParentDelivery($parent, 'contingent.promotion.applied');
            $notice = Notification::query()->where('notifiable_id', $parent->id)->get()->first(fn (Notification $row): bool => ($row->data['event_name'] ?? null) === 'contingent.promotion.applied');
            $this->assertNotNull($notice);
            $this->assertSame('2027-10-15', $notice->data['deadline_on']);
        });
    }

    private function parentFor(User $student): User
    {
        $parent = User::factory()->create();
        ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);
        $this->enableInAppOnly($parent);

        return $parent;
    }

    private function enableInAppOnly(User $user): void
    {
        foreach (NotificationChannel::cases() as $channel) {
            NotificationPreference::factory()->create([
                'user_id' => $user->id, 'category' => NotificationCategory::Enrollment,
                'channel' => $channel, 'is_enabled' => $channel === NotificationChannel::InApp,
            ]);
        }

    }

    private function deliverOutbox(): void
    {
        $relay = app(OutboxRelay::class);
        for ($batch = 0; $batch < 10; $batch++) {
            if ($relay->sweep() === 0) {
                $undelivered = DomainEventOutbox::query()->where('status', '!=', 'delivered')->get();
                $this->assertSame([], $undelivered->map(fn (DomainEventOutbox $event): array => [
                    'name' => $event->name, 'status' => $event->status,
                ])->all());

                return;
            }
        }
        $this->fail('Outbox did not drain within ten bounded batches.');
    }

    private function assertParentDelivery(User $parent, string $eventName): void
    {
        $notices = Notification::query()->where('notifiable_id', $parent->id)
            ->get()->filter(fn (Notification $notification): bool => ($notification->data['event_name'] ?? null) === $eventName);
        $this->assertCount(1, $notices);
        $notice = $notices->sole();
        $this->assertSame(NotificationCategory::Enrollment, $notice->category);
        $this->assertSame(app(TenantContext::class)->key()->storedId(), $notice->school_id);
        $this->assertFalse($notice->delivered_in_digest);
        $this->assertNotEmpty($notice->data['event_id']);
    }
}
