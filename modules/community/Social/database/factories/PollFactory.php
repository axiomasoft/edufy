<?php

declare(strict_types=1);

namespace Social\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Social\Domain\Models\Poll;

/** @extends Factory<Poll> */
final class PollFactory extends Factory
{
    protected $model = Poll::class;

    public function definition(): array
    {
        return [
            'sockit_post_ref' => 'post-ref',
            'question' => 'Q?',
            'options' => [['id' => '1', 'text' => 'A']],
        ];
    }
}
