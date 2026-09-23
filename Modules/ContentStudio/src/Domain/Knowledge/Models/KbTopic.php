<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Models;

use Carbon\CarbonImmutable;
use ContentStudio\Database\Factories\KbTopicFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $topic_key
 * @property string $title
 * @property ?string $discipline_id
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'kb_topics')]
final class KbTopic extends Model
{
    /** @use HasFactory<KbTopicFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function newFactory(): KbTopicFactory
    {
        return KbTopicFactory::new();
    }
}
