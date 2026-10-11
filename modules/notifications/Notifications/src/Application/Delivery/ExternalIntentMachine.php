<?php

declare(strict_types=1);

namespace Notifications\Application\Delivery;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Domain\Models\NotificationExternalAuthorization;
use Notifications\Domain\Models\NotificationExternalIntent;

/** Durable external delivery. Identity and the provider are called only after the row lock is released. */
final readonly class ExternalIntentMachine
{
    public function __construct(
        private ContactDirectory $contacts,
        private ExternalDeliveryProvider $provider,
    ) {}

    public function submit(OperationRequest $request): string
    {
        $payload = $request->payload;
        $allowed = ($payload['authorization_allowed'] ?? true) === true;
        $recipients = array_values($payload['recipient_ids']);
        if ($allowed && $recipients === []) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/recipient_ids', 'reason' => 'required']]);
        }
        $caller = $request->caller->service;
        $hash = $this->hash($request);

        return DB::transaction(function () use ($request, $payload, $allowed, $recipients, $caller, $hash): string {
            $existing = NotificationExternalIntent::query()->where('caller_service', $caller)->where('operation_id', $request->operationId)->first();
            if ($existing instanceof NotificationExternalIntent) {
                $this->assertSameInput($existing, $hash);

                return $existing->id;
            }
            $byKey = NotificationExternalIntent::query()->where('caller_service', $caller)->where('delivery_key', $payload['delivery_key'])->first();
            if ($byKey instanceof NotificationExternalIntent) {
                $this->assertSameInput($byKey, $hash);

                return $byKey->id;
            }
            NotificationExternalAuthorization::query()->updateOrCreate(
                ['caller_service' => $caller, 'authorization_ref' => $payload['audience_ref']],
                ['revision' => $payload['visibility_revision'], 'allowed' => $allowed],
            );
            if (! $allowed) {
                NotificationExternalIntent::query()
                    ->where('caller_service', $caller)
                    ->where('authorization_ref', $payload['audience_ref'])
                    ->where('sensitive', true)
                    ->whereIn('state', ['pending', 'submitting'])
                    ->update(['state' => 'failed', 'reason' => 'permission']);
            }

            $row = NotificationExternalIntent::query()->create([
                'caller_service' => $caller,
                'operation_id' => $request->operationId,
                'input_hash' => $hash,
                'delivery_key' => $payload['delivery_key'],
                'category' => $payload['category'],
                'authorization_ref' => $payload['audience_ref'],
                'visibility_revision' => $payload['visibility_revision'],
                'purpose' => $payload['purpose'],
                'purpose_version' => $payload['purpose_version'],
                'recipient_ids' => $recipients,
                'sensitive' => ($payload['sensitive'] ?? false) === true,
                'state' => $allowed ? 'pending' : 'failed',
                'reason' => $allowed ? null : 'permission',
            ]);

            return $row->id;
        });
    }

    /** @return array{intent_id: string, state: string} */
    public function status(OperationRequest $request): array
    {
        $id = $request->payload['intent_id'];
        $row = NotificationExternalIntent::query()
            ->where('caller_service', $request->caller->service)
            ->where('id', $id)
            ->first();
        if (! $row instanceof NotificationExternalIntent) {
            throw new WireException(ErrorCode::NotFound);
        }

        return ['intent_id' => $row->id, 'state' => $row->state];
    }

    public function relay(int $limit = 100): int
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new \LogicException('External relay must run outside a SQL transaction.');
        }
        $ids = NotificationExternalIntent::query()->whereIn('state', ['pending', 'submitting'])
            ->orderBy('id')->limit(min(max($limit, 1), 100))->pluck('id');
        $processed = 0;
        foreach ($ids as $id) {
            // A session lock lives across network calls, with no open SQL transaction. It is released on worker
            // disconnect, so a slow live submit cannot be mistaken for crash recovery by another connection.
            $locked = DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 5101)) AS acquired', [$id]);
            if (! $locked->acquired) {
                continue;
            }
            try {
                $claimed = DB::transaction(function () use ($id): ?array {
                    $row = NotificationExternalIntent::query()->where('id', $id)->lockForUpdate()->first();
                    if (! $row instanceof NotificationExternalIntent || ! in_array($row->state, ['pending', 'submitting'], true)) {
                        return null;
                    }

                    $recover = $row->state === 'submitting';
                    if (! $recover) {
                        $row->state = 'submitting';
                        $row->provider_key = $row->provider_key ?: (string) Str::uuid7();
                        $row->save();
                    }

                    return [$row, $recover];
                });
                if ($claimed === null) {
                    continue;
                }
                [$row, $recover] = $claimed;
                $processed++;
                if ($recover) {
                    $this->reconcile($row);
                } else {
                    $this->deliver($row);
                }
            } finally {
                DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 5101)) AS released', [$id]);
            }
        }

        return $processed;
    }

    private function reconcile(NotificationExternalIntent $row): void
    {
        $results = $row->recipient_results ?? [];
        // Compatibility for a pre-fix single-recipient worker which stopped after recording provider_key.
        if ($results === []) {
            if (count($row->recipient_ids) !== 1 || ! $row->provider_key) {
                $row->state = 'operator_needed';
                $row->reason = 'missing_recipient_state';
                $row->save();

                return;
            }
            $results[$row->recipient_ids[0]] = ['state' => 'submitting', 'key' => $row->provider_key];
        }
        foreach ($results as $id => $result) {
            if ($result['state'] !== 'submitting') {
                continue;
            }
            $results[$id]['state'] = match ($this->provider->status($result['key'])) {
                'accepted' => 'confirmed',
                'rejected' => 'failed',
                'absent' => 'pending',
                default => 'operator_needed',
            };
        }
        $this->saveResults($row, $results);
    }

    private function deliver(NotificationExternalIntent $row): void
    {
        if (! $this->authorizationHolds($row)) {
            return;
        }
        $results = $row->recipient_results ?? [];
        $ids = array_values(array_filter(array_unique($row->recipient_ids),
            static fn (string $id): bool => ! isset($results[$id]) || $results[$id]['state'] === 'pending'));
        try {
            $resolved = $this->contacts->resolve($ids, $row->purpose);
        } catch (CapabilityUnavailable) {
            NotificationExternalIntent::query()->where('id', $row->id)->where('state', 'submitting')
                ->update(['state' => 'pending', 'reason' => 'contacts']);

            return;
        }
        // The owner may have accepted a revoke while contacts.resolve was in flight.
        if (! $this->authorizationHolds($row)) {
            return;
        }
        $contacts = array_column($resolved['contacts'], null, 'account_id');
        $refusals = array_column($resolved['refusals'], 'disposition', 'account_id');
        $active = [];
        $merged = [];
        foreach ($ids as $id) {
            $contact = $contacts[$id] ?? [];
            $canonical = $contact['canonical_account_id'] ?? null;
            $disposition = $contact['disposition'] ?? null;
            if (isset($refusals[$id]) || ! is_string($canonical) || $canonical === ''
                || ! in_array($disposition, ['active', 'merged'], true)) {
                $results[$id] = ['state' => 'failed', 'reason' => $refusals[$id] ?? 'missing'];

                continue;
            }
            if ($disposition === 'merged') {
                $merged[$canonical][] = $id;

                continue;
            }
            $active[$canonical][] = $id;
            $results[$id] = ['state' => 'pending', 'canonical' => $canonical, 'revision' => $contact['revision'],
                'key' => $results[$id]['key'] ?? (count($row->recipient_ids) === 1 ? $row->provider_key : (string) Str::uuid7())];
        }
        // Canonical aliases share one effect; confirmed or uncertain effects are never submitted again.
        foreach ($active as $canonical => $aliases) {
            $saved = null;
            foreach ($results as $result) {
                if (($result['canonical'] ?? null) === $canonical && $result['state'] !== 'pending') {
                    $saved = $result;
                    break;
                }
            }
            foreach ($aliases as $id) {
                $results[$id] = $saved ?? $results[$aliases[0]];
            }
        }
        $successors = [];
        foreach ($merged as $canonical => $aliases) {
            if (isset($active[$canonical])) {
                foreach ($aliases as $id) {
                    $results[$id] = $results[$active[$canonical][0]];
                }
                $active[$canonical] = [...$active[$canonical], ...$aliases];
            } else {
                // A canonical effect may have completed during an earlier partial attempt.
                $saved = null;
                foreach ($results as $result) {
                    if (($result['canonical'] ?? null) === $canonical && $result['state'] !== 'failed') {
                        $saved = $result;
                        break;
                    }
                }
                foreach ($aliases as $id) {
                    $results[$id] = $saved ?? ['state' => 'failed', 'reason' => 'merged'];
                }
                if ($saved === null) {
                    $successors[] = $canonical;
                }
            }
        }
        if ($successors !== []) {
            $this->succeedMerged($row, $successors);
        }
        $row->recipient_results = $results;
        $row->save();
        foreach ($active as $canonical => $aliases) {
            if ($results[$aliases[0]]['state'] !== 'pending') {
                continue;
            }
            if (! $this->authorizationHolds($row)) {
                return;
            }
            foreach ($aliases as $id) {
                $results[$id]['state'] = 'submitting';
            }
            $row->recipient_results = $results;
            $row->save();
            $state = match ($this->provider->submit($results[$aliases[0]]['key'], $canonical)) {
                'accepted' => 'confirmed',
                'rejected' => 'failed',
                'timeout_before_accept' => 'pending',
                default => 'uncertain',
            };
            foreach ($aliases as $id) {
                $results[$id]['state'] = $state;
                $results[$id]['reason'] = $state === 'failed' ? 'rejected' : null;
            }
            $row->recipient_results = $results;
            $row->save();
        }
        $this->saveResults($row, $results);
    }

    private function authorizationHolds(NotificationExternalIntent $row): bool
    {
        $current = NotificationExternalIntent::query()->findOrFail($row->id);
        if ($current->state !== 'submitting') {
            return false;
        }
        if (! $row->sensitive) {
            return true;
        }
        $authorization = NotificationExternalAuthorization::query()
            ->where('caller_service', $row->caller_service)->where('authorization_ref', $row->authorization_ref)->first();
        $reason = ! $authorization instanceof NotificationExternalAuthorization || ! $authorization->allowed
            ? 'permission' : ($authorization->revision !== $row->visibility_revision ? 'revision' : null);
        if ($reason !== null) {
            $current->state = 'failed';
            $current->reason = $reason;
            $current->save();

            return false;
        }

        return true;
    }

    private function succeedMerged(NotificationExternalIntent $row, array $canonicals): void
    {
        foreach (array_unique($canonicals) as $canonical) {
            NotificationExternalIntent::query()->firstOrCreate(
                ['caller_service' => $row->caller_service, 'delivery_key' => hash('sha256', $row->delivery_key.'|'.$canonical)],
                ['operation_id' => (string) Str::uuid7(), 'input_hash' => hash('sha256', 'successor:'.$row->id.':'.$canonical),
                    'category' => $row->category, 'authorization_ref' => $row->authorization_ref,
                    'visibility_revision' => $row->visibility_revision, 'purpose' => $row->purpose,
                    'purpose_version' => $row->purpose_version, 'recipient_ids' => [$canonical],
                    'sensitive' => $row->sensitive, 'state' => 'pending', 'successor_of' => $row->id],
            );
        }
    }

    private function saveResults(NotificationExternalIntent $row, array $results): void
    {
        $row->refresh();
        $row->recipient_results = $results;
        if ($row->state === 'submitting') {
            $states = array_column($results, 'state');
            $row->state = match (true) {
                in_array('submitting', $states, true) => 'submitting',
                in_array('pending', $states, true) => 'pending',
                in_array('uncertain', $states, true) => 'uncertain',
                in_array('operator_needed', $states, true) => 'operator_needed',
                in_array('failed', $states, true) || $states === [] => 'failed',
                default => 'confirmed',
            };
            $row->reason = $row->state === 'failed' ? (array_values(array_filter(array_column($results, 'reason')))[0] ?? 'missing') : null;
        }
        $row->save();
    }

    private function assertSameInput(NotificationExternalIntent $row, string $hash): void
    {
        if (! hash_equals($row->input_hash, $hash)) {
            throw new WireException(ErrorCode::IdempotencyConflict);
        }
    }

    private function hash(OperationRequest $request): string
    {
        $payload = $request->payload;
        $scope = $request->scope;
        ksort($payload);
        ksort($scope);

        return hash('sha256', (string) json_encode([
            'operation' => $request->operation->id,
            'scope' => $scope,
            'payload' => $payload,
            'expected_revision' => $request->expectedRevision,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
