<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\CntTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $template_key
 * @property string $title
 * @property array<string, mixed> $structure
 * @property array<string, mixed>|null $style_tags
 * @property int|null $target_age_min
 * @property int|null $target_age_max
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'cnt_templates')]
final class CntTemplate extends Model
{
    /** @use HasFactory<CntTemplateFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'structure' => 'array',
            'style_tags' => 'array',
            'is_active' => 'boolean',
        ];
    }

    protected static function newFactory(): CntTemplateFactory
    {
        return CntTemplateFactory::new();
    }
}
