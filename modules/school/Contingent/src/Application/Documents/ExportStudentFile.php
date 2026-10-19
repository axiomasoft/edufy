<?php

declare(strict_types=1);

namespace Contingent\Application\Documents;

use Contingent\Application\Ports\Identity\SchoolPermissionReader;
use Contingent\Contracts\StudentAcademicRecordReader;
use Contingent\Contracts\StudentFile;
use Contingent\Contracts\StudentFileExport;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use LogicException;

final readonly class ExportStudentFile implements StudentFileExport
{
    public function __construct(private StudentAcademicRecordReader $academicRecords, private AuditPort $audit, private TenantContext $tenant, private SchoolPermissionReader $permissions) {}

    public function export(string $studentId, string $actorId): StudentFile
    {
        $schoolId = $this->tenant->key()->storedId();
        $role = $this->permissions->roleFor(actorId: $actorId, permission: 'app.contingent.documents.read');
        if ($role === null || ! SchoolEnrollment::query()->where(column: 'student_id', operator: '=', value: $studentId)->exists()) {
            throw new LogicException('Экспорт требует права чтения контингента и ученика текущей школы.');
        }
        $record = new AuditRecord(action: 'contingent.student_file.exported', actorId: $actorId, actorRole: $role, panel: 'app', schoolId: $schoolId, accessKind: 'read', objectType: 'student_file', objectId: $studentId, payload: ['sections' => ['education_documents', 'academic_record']]);

        $file = $this->audit->sensitiveRead(record: $record, read: function () use ($studentId): StudentFile {
            $documents = EducationDocument::query()->where(column: 'student_id', operator: '=', value: $studentId)->orderBy(column: 'issued_on')->get()->map(fn (EducationDocument $document): array => ['id' => $document->id, 'level' => $document->level->value, 'kind' => $document->doc_kind->value, 'issued_on' => $document->issued_on->toDateString(), 'blank_number' => $document->blank_number])->all();

            return new StudentFile(studentId: $studentId, educationDocuments: array_values($documents), academicRecord: $this->academicRecords->forStudent(studentId: $studentId));
        });

        if (! $file instanceof StudentFile) {
            throw new LogicException('Аудируемый экспорт личного дела вернул неверный тип результата.');
        }

        return $file;
    }
}
