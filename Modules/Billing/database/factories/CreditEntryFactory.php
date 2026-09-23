<?php

declare(strict_types=1);

namespace Billing\Database\Factories;

use Billing\Contracts\CreditEntryType;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CreditEntry> */
final class CreditEntryFactory extends Factory
{
    protected $model = CreditEntry::class;

    public function definition(): array
    {
        return [
            'account_id' => CreditAccount::factory(),
            'prev_entry_id' => null,
            'seq' => 1,
            'delta' => '10.0000',
            'balance_after' => '10.0000',
            'entry_type' => CreditEntryType::Purchase->value,
        ];
    }

    public function consume(string $referenceType, string $referenceId): static
    {
        return $this->state(fn (): array => [
            'entry_type' => CreditEntryType::Consume->value,
            'delta' => '-1.0000',
            'balance_after' => '9.0000',
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
        ]);
    }

    public function planGrant(string $periodKey): static
    {
        return $this->state(fn (): array => [
            'entry_type' => CreditEntryType::PlanGrant->value,
            'delta' => '100.0000',
            'balance_after' => '100.0000',
            'period_key' => $periodKey,
        ]);
    }

    public function forAccount(CreditAccount $account): static
    {
        return $this->state(fn (): array => ['account_id' => $account->id]);
    }

    public function nextSeqFor(CreditAccount $account): static
    {
        $max = CreditEntry::query()->where('account_id', $account->id)->max('seq');
        $next = is_numeric($max) ? (int) $max + 1 : 1;

        return $this->state(fn (): array => ['seq' => $next]);
    }

    public function withId(string $id): static
    {
        return $this->state(fn (): array => ['id' => $id]);
    }

    public function reference(string $type, ?string $id = null): static
    {
        return $this->state(fn (): array => [
            'reference_type' => $type,
            'reference_id' => $id ?? (string) Str::uuid7(),
        ]);
    }
}
