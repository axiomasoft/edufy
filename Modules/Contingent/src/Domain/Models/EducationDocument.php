<?php

declare(strict_types=1);

namespace Contingent\Domain\Models;

use Contingent\Database\Factories\EducationDocumentFactory;
use Contingent\Domain\Enums\DocumentReceiptKind;
use Contingent\Domain\Enums\EducationDocumentKind;
use Contingent\Domain\Enums\EducationLevel;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $student_id
 * @property EducationLevel $level
 * @property EducationDocumentKind $doc_kind
 * @property \Carbon\CarbonImmutable $issued_on
 * @property string $blank_number
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_education_documents')]
final class EducationDocument extends Model
{
    /** @use HasFactory<EducationDocumentFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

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
