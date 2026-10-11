<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Documents;

use Contingent\Application\Documents\RegisterOrder;
use Contingent\Application\Ports\Files\AttachFile;
use Contingent\Contracts\StudentFile;
use Contingent\Contracts\StudentFileExport;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\AttachableRegistry;
use Files\Domain\Models\File;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\DataLifecycleRegistry;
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

        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $staff): void {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $staff->id, 'position' => 'admin']);
            $file = File::factory()->create(['school_id' => $school->id, 'uploaded_by' => $staff->id]);
            $order = app(RegisterOrder::class)->register(['order_no' => '42', 'issued_on' => '2026-06-20', 'order_type' => 'certificate_issue', 'signed_by' => $staff->id, 'is_external' => false, 'file_id' => $file->id]);
            $enrollment = SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'entry_order_id' => $order->id]);
            EducationDocument::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'order_id' => $order->id, 'issued_by' => $staff->id]);

            /** @var StudentFile $first */
            $first = app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $school->id, operation: fn () => app(StudentFileExport::class)->export(studentId: $student->id, actorId: $staff->id));
            /** @var StudentFile $second */
            $second = app(SchoolContextResolver::class)->runForSchool(userId: $staff->id, schoolId: $school->id, operation: fn () => app(StudentFileExport::class)->export(studentId: $student->id, actorId: $staff->id));

            $this->assertSame($student->id, $first->studentId);
            $this->assertSame($order->id, $enrollment->entry_order_id);
            $this->assertSame($file->id, $order->file_id);
            $this->assertSame(EnrollmentOrder::class, $file->refresh()->attachable_type);
            $this->assertSame($order->id, $file->refresh()->attachable_id);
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
        $this->assertInstanceOf(ErasureHandler::class, $lifecycle->erasureFor(EnrollmentOrder::class));
        $this->assertInstanceOf(ErasureHandler::class, $lifecycle->erasureFor(EducationDocument::class));
    }

    public function test_does_not_expose_another_school_education_document_through_the_scoped_model(): void
    {
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();
        $student = User::factory()->create();
        $staff = User::factory()->create();

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolB->id), function () use ($schoolB, $student, $staff): void {
            $year = AcademicYear::factory()->create(['school_id' => $schoolB->id]);
            EducationDocument::factory()->create(['school_id' => $schoolB->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'issued_by' => $staff->id]);
        });

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolA->id), function () use ($student): void {
            $this->assertSame(0, EducationDocument::query()->where(column: 'student_id', operator: '=', value: $student->id)->count());
        });
    }

    public function test_rolls_back_order_registration_when_the_file_cannot_be_attached(): void
    {
        $school = School::factory()->create();
        $staff = User::factory()->create();

        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $staff): void {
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

    public function test_inv110_rejects_registry_and_blank_collisions_and_invalid_duplicate_links(): void
    {
        $school = School::factory()->create();
        $student = User::factory()->create();
        $staff = User::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $staff): void {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $base = ['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'issued_by' => $staff->id, 'level' => 'basic_general'];
            $original = EducationDocument::factory()->create([...$base, 'blank_number' => 'UNIQUE-BLANK', 'registry_no' => 42]);
            foreach ([
                ['registry_no' => 42],
                ['blank_number' => 'UNIQUE-BLANK'],
                ['doc_kind' => 'duplicate', 'replaces_document_id' => null],
                ['doc_kind' => 'appendix_duplicate', 'replaces_document_id' => null],
                ['doc_kind' => 'certificate', 'replaces_document_id' => $original->id],
            ] as $invalid) {
                try {
                    DB::transaction(fn () => EducationDocument::factory()->create([...$base, ...$invalid]));
                    $this->fail('Invalid document registration accepted.');
                } catch (QueryException) {
                    $this->assertSame(1, EducationDocument::query()->count());
                }
            }
            $duplicate = EducationDocument::factory()->create([...$base, 'doc_kind' => 'duplicate', 'replaces_document_id' => $original->id]);
            $this->assertSame($original->id, $duplicate->replaces_document_id);
            EducationDocument::factory()->create([...$base, 'level' => 'secondary_general', 'registry_no' => 42]);
            $this->assertSame(3, EducationDocument::query()->count());
            $other = School::factory()->create();
            app(TenantContext::class)->runFor(new TenantKey('school', $other->id), function () use ($other, $student, $staff): void {
                $year = AcademicYear::factory()->create(['school_id' => $other->id]);
                $attributes = ['school_id' => $other->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'issued_by' => $staff->id];
                EducationDocument::factory()->create([...$attributes, 'registry_no' => 42]);
                $this->expectException(QueryException::class);
                EducationDocument::factory()->create([...$attributes, 'blank_number' => 'UNIQUE-BLANK']);
            });
        });
    }

    public function test_external_registry_order_requires_an_issuer_and_forbids_a_platform_signer(): void
    {
        $school = School::factory()->create();
        $staff = User::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($staff): void {
            $base = ['order_no' => 'external-1', 'issued_on' => '2026-09-01', 'order_type' => 'admission', 'is_external' => true];
            foreach ([['signed_by' => null, 'external_issuer' => null], ['signed_by' => $staff->id, 'external_issuer' => 'External school']] as $invalid) {
                try {
                    app(RegisterOrder::class)->register([...$base, ...$invalid]);
                    $this->fail('Invalid external order accepted.');
                } catch (QueryException) {
                    $this->assertSame(0, EnrollmentOrder::query()->count());
                }
            }
            $order = app(RegisterOrder::class)->register([...$base, 'signed_by' => null, 'external_issuer' => 'External school']);
            $this->assertNull($order->signed_by);
            $this->assertSame('External school', $order->external_issuer);
        });
    }
}
