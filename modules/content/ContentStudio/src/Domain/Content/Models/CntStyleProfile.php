<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\CntStyleProfileFactory;
use Edufy\Kernel\Lifecycle\PersonalData;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $title
 * @property string|null $description
 * @property string|null $character_sheet_ref
 * @property array<string, mixed>|null $palette
 * @property string|null $voice_profile_ref
 * @property string|null $tone
 * @property CarbonImmutable|null $locked_at
 * @property string $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'created_by')]
#[Table(name: 'cnt_style_profiles')]
final class CntStyleProfile extends Model
{
    /** @use HasFactory<CntStyleProfileFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'palette' => 'array',
            'locked_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): CntStyleProfileFactory
    {
        return CntStyleProfileFactory::new();
    }
}
