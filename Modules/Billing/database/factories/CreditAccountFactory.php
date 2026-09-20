<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\Models\CreditAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<CreditAccount> */
final class CreditAccountFactory extends Factory
{
    protected $model = CreditAccount::class;

    public function definition(): array
    {
        return [
            'holder_type' => (new School)->getMorphClass(),
            'holder_id' => (string) Str::uuid7(),
            'balance' => '0.0000',
        ];
    }
}
