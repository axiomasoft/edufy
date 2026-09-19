<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use ContentStudio\Database\Factories\KbEntryFactory;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\ValueObjects\KbContentEnvelope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Platform\Contracts\PersonalData;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $topic_id
 * @property ?string $source_id
 * @property ?string $scope_type
 * @property ?string $scope_id
 * @property KbEntryMode $mode
 * @property int $version
 * @property array<string, mixed> $content
 * @property KbEntryStatus $status
 * @property string $created_by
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
            'mode' => KbEntryMode::class,
            'status' => KbEntryStatus::class,
            'moderated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $entry): void {
            KbContentEnvelope::assertValid($entry->content);
        });
    }

    public function scope(): MorphTo
    {
        return $this->morphTo();
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(KbSource::class, 'source_id');
    }

    protected static function newFactory(): KbEntryFactory
    {
        return KbEntryFactory::new();
    }
}
