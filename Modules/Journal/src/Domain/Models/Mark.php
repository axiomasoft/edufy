<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\MarkFactory;
use Journal\Domain\Enums\MarkKind;
use Journal\Domain\Enums\MarkSource;
use Platform\Domain\Models\BelongsToSchool;

#[Table(name: 'jrn_marks')]
final class Mark extends Model
{
    /** @use HasFactory<MarkFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['mark_kind' => MarkKind::class, 'numeric_value' => 'decimal:2', 'source' => MarkSource::class, 'weight' => 'decimal:2'];
    }

    protected static function newFactory(): MarkFactory
    {
        return MarkFactory::new();
    }
}
