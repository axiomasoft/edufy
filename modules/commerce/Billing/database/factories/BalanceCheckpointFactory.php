<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BalanceCheckpoint> */
final class BalanceCheckpointFactory extends Factory
{
    protected $model = BalanceCheckpoint::class;

    public function definition(): array
    {
        return [
            'account_id' => CreditAccount::factory(),
            'as_of' => now('UTC'),
            'snapshot_balance' => '0.0000',
            'last_seq' => 0,
        ];
    }
}
