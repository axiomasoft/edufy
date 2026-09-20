<?php

declare(strict_types=1);

namespace Clubs\Database\Factories;

use Clubs\Domain\Models\ClubSession;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClubSession> */
final class ClubSessionFactory extends Factory
{
    protected $model = ClubSession::class;

    public function definition(): array
    {
        return ['date' => now()->toDateString(), 'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'status' => 'planned'];
    }
}
