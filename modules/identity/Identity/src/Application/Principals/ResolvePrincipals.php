<?php

declare(strict_types=1);

namespace Identity\Application\Principals;

use Identity\Contracts\AgeBand;
use Identity\Contracts\StudentAgeReader;
use Identity\Domain\Models\User;

/**
 * Batched principal facts for identity.principal.resolve: status, canonical id, history, flags and age facts.
 * Never exposes birth_date or profile fields. Two queries for the batch plus age facts per live account.
 */
final readonly class ResolvePrincipals
{
    public const int MAX_IDS = 200;

    public function __construct(private StudentAgeReader $ages) {}

    /**
     * @param  list<string>  $accountIds  unique uuids, 1..200
     * @return list<array<string, mixed>>
     */
    public function execute(array $accountIds): array
    {
        /** @var array<string, User> $rows */
        $rows = User::withTrashed()->whereIn('id', $accountIds)->get()->keyBy('id')->all();

        $targets = [];
        foreach ($rows as $user) {
            $targets[$user->merged_into_id ?? $user->id] = true;
        }
        $canonical = $targets === [] ? collect() : User::query()->whereIn('id', array_keys($targets))->whereNull('merged_into_id')->pluck('id')->flip();
        $aliases = $canonical->isEmpty() ? collect() : User::withTrashed()->whereIn('merged_into_id', $canonical->keys()->all())->orderBy('id')->get(['id', 'merged_into_id'])->groupBy('merged_into_id');

        $result = [];
        foreach ($accountIds as $id) {
            $user = $rows[$id] ?? null;
            if ($user === null) {
                $result[] = self::missing($id);

                continue;
            }
            $target = $user->merged_into_id ?? $user->id;
            $canonicalId = $canonical->has($target) ? $target : null;
            $history = [];
            if ($canonicalId !== null) {
                $history = collect([$canonicalId])->merge($aliases->get($canonicalId, collect())->pluck('id'))->unique()->sort()->values()->all();
            }
            $erased = $user->deleted_at !== null;
            $merged = $user->merged_into_id !== null;
            $status = match (true) {
                $erased => 'erased',
                $merged => 'merged',
                $user->blocked_at !== null => 'suspended',
                default => 'active',
            };
            $live = ! $erased && ! $merged;
            $result[] = [
                'account_id' => $id,
                'exists' => true,
                'canonical_id' => $canonicalId,
                'history_ids' => $history,
                'status' => $status,
                'writable' => $status === 'active', // F-4: suspended, merged and erased accounts are never writable
                'platform_administrator' => $live && $user->is_platform_admin,
                'notifiable' => ! $erased,
                'age' => $live ? $this->age($id) : ['years' => null, 'band' => null, 'minor' => null],
            ];
        }

        return $result;
    }

    /** @return array{years: int|null, band: string|null, minor: bool|null} */
    private function age(string $id): array
    {
        $band = $this->ages->ageBand($id);

        return [
            'years' => $this->ages->ageYears($id),
            'band' => $band === AgeBand::Unknown ? null : $band->value,
            'minor' => $this->ages->isMinor($id),
        ];
    }

    /** @return array<string, mixed> */
    private static function missing(string $id): array
    {
        return [
            'account_id' => $id, 'exists' => false, 'canonical_id' => null, 'history_ids' => [], 'status' => 'missing',
            'writable' => false, 'platform_administrator' => false, 'notifiable' => false,
            'age' => ['years' => null, 'band' => null, 'minor' => null],
        ];
    }
}
