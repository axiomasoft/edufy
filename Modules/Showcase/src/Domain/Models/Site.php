<?php

declare(strict_types=1);

namespace Showcase\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use Showcase\Database\Factories\SiteFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $slug
 * @property string|null $custom_domain
 * @property string $title
 * @property string $theme
 * @property array<string, mixed>|null $settings
 * @property bool $is_published
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'pub_sites')]
final class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'is_published' => 'boolean',
            'published_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): SiteFactory
    {
        return SiteFactory::new();
    }
}
