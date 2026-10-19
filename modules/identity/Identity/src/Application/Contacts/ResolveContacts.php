<?php

declare(strict_types=1);

namespace Identity\Application\Contacts;

use Identity\Domain\Models\User;

/**
 * Read-only in-app contact for a canonical account. No profile fields are returned.
 *
 * @phpstan-type Contact array{account_id: string, canonical_account_id: string, channel: string, disposition: string, revision: int}
 * @phpstan-type Refusal array{account_id: string, disposition: string}
 * @phpstan-type Row array{merged_into_id: string|null, blocked: bool, deleted: bool, revision: int}
 */
final class ResolveContacts
{
    private const MAX_FOLLOWS = 8;

    private const CHANNEL = 'in_app';

    /**
     * @param  list<mixed>  $accountIds
     * @return array{contacts: list<Contact>, refusals: list<Refusal>}
     */
    public function execute(array $accountIds): array
    {
        $requested = [];
        foreach ($accountIds as $accountId) {
            if (! is_string($accountId)) {
                continue;
            }
            $key = strtolower($accountId);
            if (! isset($requested[$key])) {
                $requested[$key] = $accountId;
            }
        }
        if ($requested === []) {
            return ['contacts' => [], 'refusals' => []];
        }

        $rows = $this->load(array_keys($requested));
        $contacts = [];
        $refusals = [];
        foreach ($requested as $key => $accountId) {
            $resolved = $this->one($accountId, $key, $rows);
            if (isset($resolved['canonical_account_id'])) {
                $contacts[] = $resolved;
            } else {
                $refusals[] = $resolved;
            }
        }

        return ['contacts' => $contacts, 'refusals' => $refusals];
    }

    /**
     * @param  list<string>  $roots
     * @return array<string, Row>
     */
    private function load(array $roots): array
    {
        $loaded = [];
        $pending = $roots;
        for ($depth = 0; $depth <= self::MAX_FOLLOWS && $pending !== []; $depth++) {
            $missing = [];
            foreach ($pending as $id) {
                if (! isset($loaded[$id])) {
                    $missing[$id] = $id;
                }
            }
            $pending = [];
            if ($missing === []) {
                break;
            }
            $users = User::withTrashed()
                ->whereIn(column: 'id', values: array_values($missing))
                ->get(columns: ['id', 'merged_into_id', 'blocked_at', 'principal_revision', 'deleted_at']);
            foreach ($users as $user) {
                $id = strtolower((string) $user->id);
                $next = is_string($user->merged_into_id) && $user->merged_into_id !== ''
                    ? strtolower($user->merged_into_id)
                    : null;
                $loaded[$id] = [
                    'merged_into_id' => $next,
                    'blocked' => $user->blocked_at !== null,
                    'deleted' => $user->deleted_at !== null,
                    'revision' => (int) $user->principal_revision,
                ];
                if ($next !== null && ! isset($loaded[$next])) {
                    $pending[] = $next;
                }
            }
        }

        return $loaded;
    }

    /**
     * @param  array<string, Row>  $rows
     * @return Contact|Refusal
     */
    private function one(string $requestedId, string $key, array $rows): array
    {
        $current = $key;
        $seen = [];
        for ($hop = 0; $hop <= self::MAX_FOLLOWS; $hop++) {
            if (isset($seen[$current])) {
                return $this->refusal(accountId: $requestedId, disposition: 'missing');
            }
            $seen[$current] = true;
            $row = $rows[$current] ?? null;
            if ($row === null) {
                return $this->refusal(accountId: $requestedId, disposition: 'missing');
            }
            $next = $row['merged_into_id'];
            if ($next !== null) {
                if ($hop === self::MAX_FOLLOWS) {
                    return $this->refusal(accountId: $requestedId, disposition: 'missing');
                }
                $current = $next;

                continue;
            }
            if ($row['deleted']) {
                return $this->refusal(accountId: $requestedId, disposition: 'missing');
            }
            if ($row['blocked']) {
                return $this->refusal(accountId: $requestedId, disposition: 'revoked');
            }

            return [
                'account_id' => $requestedId,
                'canonical_account_id' => $current,
                'channel' => self::CHANNEL,
                'disposition' => $current === $key ? 'active' : 'merged',
                'revision' => $row['revision'],
            ];
        }

        return $this->refusal(accountId: $requestedId, disposition: 'missing');
    }

    /** @return Refusal */
    private function refusal(string $accountId, string $disposition): array
    {
        return ['account_id' => $accountId, 'disposition' => $disposition];
    }
}
