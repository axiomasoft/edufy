<?php

declare(strict_types=1);

namespace Social\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;
use Social\Database\Factories\PollVoteFactory;

/**
 * @property string $poll_id
 * @property string $voter_id
 * @property array<int, string> $option_ids
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'voter_id')]
#[Table(name: 'soc_poll_votes')]
final class PollVote extends Model
{
    /** @use HasFactory<PollVoteFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $primaryKey = 'poll_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'option_ids' => 'array',
        ];
    }

    protected static function newFactory(): PollVoteFactory
    {
        return PollVoteFactory::new();
    }
}
