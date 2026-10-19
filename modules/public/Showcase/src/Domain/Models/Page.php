<?php

declare(strict_types=1);

namespace Showcase\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Showcase\Database\Factories\PageFactory;
use Showcase\Domain\Enums\PageStatus;

/**
 * @property string $id
 * @property string $site_id
 * @property string $slug
 * @property string $title
 * @property array<string, mixed> $blocks
 * @property PageStatus $status
 * @property int $sort_order
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'pub_pages')]
final class Page extends Model
{
    /** @use HasFactory<PageFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'blocks' => 'array',
            'status' => PageStatus::class,
            'published_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): PageFactory
    {
        return PageFactory::new();
    }
}
