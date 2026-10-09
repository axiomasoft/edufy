<?php

declare(strict_types=1);

namespace Social\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;
use Social\Database\Factories\PollFactory;

/**
 * @property string $id
 * @property string $sockit_post_ref
 * @property string $question
 * @property array<string, mixed> $options
 * @property bool $multiple
 * @property CarbonImmutable|null $closes_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'sockit_post_ref')]
#[Table(name: 'soc_polls')]
final class Poll extends Model
{
    /** @use HasFactory<PollFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'multiple' => 'boolean',
            'closes_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): PollFactory
    {
        return PollFactory::new();
    }
}
