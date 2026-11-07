<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\KbSourceFactory;
use ContentStudio\Domain\Knowledge\Enums\KbEditionKind;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\ValueObjects\ExtractionChecklist;
use ContentStudio\Domain\Knowledge\ValueObjects\SourceAuthors;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $title
 * @property KbSourceType $source_type
 * @property KbEditionKind $edition_kind
 * @property ?string $original_edition_source_id
 * @property list<array<string, mixed>> $authors
 * @property bool $legal_entity_rightsholder_before_1993
 * @property ?int $first_lawful_publication_year
 * @property ?string $public_domain_basis
 * @property ?string $license_basis
 * @property string|null $original_author
 * @property int|null $original_publication_year
 * @property string|null $publisher
 * @property KbLegalStatus $legal_status
 * @property string|null $legal_review_notes
 * @property string|null $legal_reviewed_by
 * @property CarbonImmutable|null $legal_reviewed_at
 * @property ?array<string, mixed> $extraction_method
 * @property string $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'created_by')]
#[Table(name: 'kb_sources')]
final class KbSource extends Model
{
    /** @use HasFactory<KbSourceFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'source_type' => KbSourceType::class,
            'edition_kind' => KbEditionKind::class,
            'source_revision' => 'integer',
            'authors' => 'array',
            'legal_entity_rightsholder_before_1993' => 'bool',
            'legal_status' => KbLegalStatus::class,
            'extraction_method' => 'array',
            'legal_reviewed_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<KbMaterialOriginal, $this> */
    public function originals(): HasMany
    {
        return $this->hasMany(KbMaterialOriginal::class, 'source_id');
    }

    /** @return HasMany<KbMaterialRightsRevision, $this> */
    public function rightsRevisions(): HasMany
    {
        return $this->hasMany(KbMaterialRightsRevision::class, 'source_id');
    }

    protected static function booted(): void
    {
        self::saving(function (self $source): void {
            SourceAuthors::assertValid($source->authors);
            ExtractionChecklist::assertValid($source->extraction_method);

            if ($source->source_type === KbSourceType::ExtractedMethodology) {
                $checklist = ExtractionChecklist::fromArray($source->extraction_method);
                if ($checklist === null || ! $checklist->isComplete()) {
                    throw new \InvalidArgumentException('Extracted methodology sources require a complete extraction checklist.');
                }
            }
        });
    }

    /** @return BelongsTo<KbSource, $this> */
    public function originalEdition(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_edition_source_id');
    }

    protected static function newFactory(): KbSourceFactory
    {
        return KbSourceFactory::new();
    }
}
