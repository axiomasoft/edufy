<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\KbEntryFactory;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\ValueObjects\KbContentEnvelope;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $id
 * @property string $topic_id
 * @property ?string $source_id
 * @property ?string $scope_type
 * @property ?string $scope_id
 * @property KbEntryMode $mode
 * @property int $version
 * @property int $material_revision
 * @property string|null $published_basis_id
 * @property array<string, mixed> $content
 * @property int|null $age_min
 * @property int|null $age_max
 * @property KbEntryStatus $status
 * @property string|null $moderated_by
 * @property CarbonImmutable|null $moderated_at
 * @property string $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read KbSource|null $source
 */
#[PersonalData(subject: 'created_by')]
#[Table(name: 'kb_entries')]
final class KbEntry extends Model
{
    /** @use HasFactory<KbEntryFactory> */
    use HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'material_revision' => 'integer',
            'mode' => KbEntryMode::class,
            'status' => KbEntryStatus::class,
            'moderated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        self::saving(function (self $entry): void {
            KbContentEnvelope::assertValid($entry->content);
        });
    }

    /** @return MorphTo<Model, $this> */
    public function scope(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<KbSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(KbSource::class, 'source_id');
    }

    protected static function newFactory(): KbEntryFactory
    {
        return KbEntryFactory::new();
    }
}
