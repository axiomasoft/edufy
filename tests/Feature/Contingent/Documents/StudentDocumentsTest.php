<?php

declare(strict_types=1);

namespace Tests\Feature\Contingent\Documents;

use Contingent\Application\Documents\RegisterOrder;
use Contingent\Contracts\StudentFileExport;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachFile;
use Files\Domain\Models\File;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\AuditLog;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class ContingentDocumentsTest extends TestCase
{
    use DatabaseMigrations;

    public function test_registers_an_order_exports_the_student_file_and_writes_one_durable_audit_read_per_export(): void
    {
        $school = School::factory()->create();
        $student = User::factory()->create();
        $staff = User::factory()->create();

        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $student, $staff): void {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $staff->id, 'position' => 'admin']);
            $file = File::factory()->create(['school_id' => $school->id, 'uploaded_by' => $staff->id]);
            $order = app(RegisterOrder::class)->register(['order_no' => '42', 'issued_on' => '2026-06-20', 'order_type' => 'certificate_issue', 'signed_by' => $staff->id, 'is_external' => false, 'file_id' => $file->id]);
            $enrollment = SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'entry_order_id' => $order->id]);
            EducationDocument::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'order_id' => $order->id, 'issued_by' => $staff->id]);

            $first = app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $school->id, operation: fn () => app(StudentFileExport::class)->export(studentId: $student->id, actorId: $staff->id));
            $second = app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $school->id, operation: fn () => app(StudentFileExport::class)->export(studentId: $student->id, actorId: $staff->id));

            $this->assertSame($student->id, $first->studentId);
            $this->assertSame($order->id, $enrollment->entry_order_id);
            $this->assertSame($file->id, $order->file_id);
            $this->assertSame(EnrollmentOrder::class, $file->fresh()->attachable_type);
            $this->assertSame($order->id, $file->fresh()->attachable_id);
            $this->assertCount(1, $first->educationDocuments);
            $this->assertCount(1, $second->educationDocuments);
            $this->assertSame(2, AuditLog::query()->where(column: 'action', operator: '=', value: 'contingent.student_file.exported')->count());

            $this->expectException(QueryException::class);
            $order->delete();
        });
    }

    public function test_registers_both_document_carriers_for_files_and_lifecycle_retention(): void
    {
        $attachments = app(AttachableRegistry::class);
        $lifecycle = app(DataLifecycleRegistry::class);

        $this->assertTrue($attachments->has(EnrollmentOrder::class));
        $this->assertTrue($attachments->has(EducationDocument::class));
        $this->assertNotNull($lifecycle->erasureFor(EnrollmentOrder::class));
        $this->assertNotNull($lifecycle->erasureFor(EducationDocument::class));
    }

    public function test_does_not_expose_another_school_education_document_through_the_scoped_model(): void
    {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $student = User::factory()->create();
        $staff = User::factory()->create();

        app(TenantContext::class)->runForSchool(schoolId: $schoolB->id, operation: function () use ($schoolB, $student, $staff): void {
            $year = AcademicYear::factory()->create(['school_id' => $schoolB->id]);
            EducationDocument::factory()->create(['school_id' => $schoolB->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'issued_by' => $staff->id]);
        });

        app(TenantContext::class)->runForSchool(schoolId: $schoolA->id, operation: function () use ($student): void {
            $this->assertSame(0, EducationDocument::query()->where(column: 'student_id', operator: '=', value: $student->id)->count());
        });
    }

    public function test_rolls_back_order_registration_when_the_file_cannot_be_attached(): void
    {
        $school = School::factory()->create();
        $staff = User::factory()->create();

        app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $staff): void {
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $staff->id, 'position' => 'admin']);
            $attachedOrder = EnrollmentOrder::factory()->create(['school_id' => $school->id, 'signed_by' => $staff->id]);
            $file = File::factory()->create(['school_id' => $school->id, 'uploaded_by' => $staff->id]);
            app(AttachFile::class)->attach(fileId: $file->id, attachableType: EnrollmentOrder::class, attachableId: $attachedOrder->id);

            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('Файл уже прикреплён к другому носителю.');

            try {
                app(RegisterOrder::class)->register(['order_no' => '43', 'issued_on' => '2026-06-20', 'order_type' => 'certificate_issue', 'signed_by' => $staff->id, 'is_external' => false, 'file_id' => $file->id]);
            } finally {
                $this->assertSame(1, EnrollmentOrder::query()->count());
            }
        });
    }
}
