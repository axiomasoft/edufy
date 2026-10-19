<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CreditAccount> */
final class CreditAccountFactory extends Factory
{
    protected $model = CreditAccount::class;

    public function definition(): array
    {
        return [
            'holder_type' => LegacyMorphTypes::SCHOOL,
            'holder_id' => (string) Str::uuid7(),
            'balance' => '0.0000',
        ];
    }
}
