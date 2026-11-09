<?php

declare(strict_types=1);

namespace Social\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Social\Domain\Models\PollVote;

/** @extends Factory<PollVote> */
final class PollVoteFactory extends Factory
{
    protected $model = PollVote::class;

    public function definition(): array
    {
        return [
            'poll_id' => (string) Str::uuid7(),
            'voter_id' => (string) Str::uuid7(),
            'option_ids' => ['1'],
        ];
    }
}
