<?php

declare(strict_types=1);

namespace Clubs\Database\Factories;

use Clubs\Domain\Models\ClubMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClubMember> */
final class ClubMemberFactory extends Factory
{
    protected $model = ClubMember::class;

    public function definition(): array
    {
        return ['status' => 'pending'];
    }
}
