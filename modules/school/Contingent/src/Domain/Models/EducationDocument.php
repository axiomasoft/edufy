<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Carbon\CarbonImmutable;
use Contingent\Database\Factories\EducationDocumentFactory;
use Contingent\Domain\Enums\DocumentReceiptKind;
use Contingent\Domain\Enums\EducationDocumentKind;
use Contingent\Domain\Enums\EducationLevel;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $academic_year_id
 * @property EducationLevel $level
 * @property EducationDocumentKind $doc_kind
 * @property bool $with_honors
 * @property string $blank_number
 * @property int $registry_no
 * @property CarbonImmutable $issued_on
 * @property string|null $order_id
 * @property string $issued_by
 * @property DocumentReceiptKind|null $receipt_kind
 * @property CarbonImmutable|null $received_at
 * @property string|null $postal_ref
 * @property string|null $replaces_document_id
 * @property string|null $file_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_education_documents')]
final class EducationDocument extends Model
{
    /** @use HasFactory<EducationDocumentFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['issued_on' => 'immutable_date', 'received_at' => 'immutable_date', 'with_honors' => 'boolean', 'level' => EducationLevel::class, 'doc_kind' => EducationDocumentKind::class, 'receipt_kind' => DocumentReceiptKind::class];
    }

    protected static function newFactory(): EducationDocumentFactory
    {
        return EducationDocumentFactory::new();
    }
}
