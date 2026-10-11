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
                    ->where('state', 'pending')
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
        $limit = min(max($limit, 1), 100);
        $leftovers = DB::transaction(fn () => NotificationExternalIntent::query()
            ->where('state', 'submitting')
            ->orderBy('id')
            ->limit($limit)
            ->lock('FOR UPDATE SKIP LOCKED')
            ->get());
        $fresh = DB::transaction(function () use ($limit) {
            $rows = NotificationExternalIntent::query()
                ->where('state', 'pending')
                ->orderBy('id')
                ->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();
            foreach ($rows as $row) {
                $row->state = 'submitting';
                $row->provider_key = $row->provider_key ?: (string) Str::uuid7();
                $row->save();
            }

            return $rows;
        });
        foreach ($leftovers as $row) {
            $this->reconcile($row);
        }
        foreach ($fresh as $row) {
            $this->deliver($row);
        }

        return $leftovers->count() + $fresh->count();
    }

    private function reconcile(NotificationExternalIntent $row): void
    {
        if (! is_string($row->provider_key) || $row->provider_key === '') {
            $this->saveIfSubmitting($row->id, 'operator_needed', 'missing_key');

            return;
        }
        $state = match ($this->provider->status($row->provider_key)) {
            'accepted' => 'confirmed',
            'rejected' => 'failed',
            'absent' => 'pending',
            default => 'operator_needed',
        };
        $this->saveIfSubmitting($row->id, $state, $state === 'failed' ? 'rejected' : null);
    }

    private function deliver(NotificationExternalIntent $row): void
    {
        if ($row->sensitive && ! $this->authorizationHolds($row)) {
            return;
        }
        $recipientId = $row->recipient_ids[0] ?? null;
        if (! is_string($recipientId) || $recipientId === '') {
            $this->saveIfSubmitting($row->id, 'failed', 'missing');

            return;
        }
        try {
            $resolved = $this->contacts->resolve([$recipientId], $row->purpose);
        } catch (CapabilityUnavailable) {
            $this->saveIfSubmitting($row->id, 'pending', 'contacts');

            return;
        }
        foreach ($resolved['refusals'] as $refusal) {
            if (($refusal['account_id'] ?? null) === $recipientId) {
                $disposition = $refusal['disposition'] ?? 'missing';
                $this->saveIfSubmitting($row->id, 'failed', is_string($disposition) ? $disposition : 'missing');

                return;
            }
        }
        $contact = null;
        foreach ($resolved['contacts'] as $candidate) {
            if (($candidate['account_id'] ?? null) === $recipientId) {
                $contact = $candidate;
                break;
            }
        }
        if (! is_array($contact)) {
            $this->saveIfSubmitting($row->id, 'failed', 'missing');

            return;
        }
        if (($contact['disposition'] ?? null) === 'merged') {
            $canonical = $contact['canonical_account_id'] ?? null;
            if (! is_string($canonical) || $canonical === '') {
                $this->saveIfSubmitting($row->id, 'failed', 'merged');

                return;
            }
            $this->succeedMerged($row, $canonical);

            return;
        }
        $canonical = $contact['canonical_account_id'] ?? null;
        if (($contact['disposition'] ?? null) !== 'active' || ! is_string($canonical) || $canonical === '') {
            $this->saveIfSubmitting($row->id, 'failed', 'missing');

            return;
        }
        $state = match ($this->provider->submit((string) $row->provider_key, $canonical)) {
            'accepted' => 'confirmed',
            'rejected' => 'failed',
            'timeout_before_accept' => 'pending',
            default => 'uncertain',
        };
        $this->saveIfSubmitting($row->id, $state, $state === 'failed' ? 'rejected' : null);
    }

    private function authorizationHolds(NotificationExternalIntent $row): bool
    {
        $authorization = NotificationExternalAuthorization::query()
            ->where('caller_service', $row->caller_service)
            ->where('authorization_ref', $row->authorization_ref)
            ->first();
        if (! $authorization instanceof NotificationExternalAuthorization || ! $authorization->allowed) {
            $this->saveIfSubmitting($row->id, 'failed', 'permission');

            return false;
        }
        if ($authorization->revision !== $row->visibility_revision) {
            $this->saveIfSubmitting($row->id, 'failed', 'revision');

            return false;
        }

        return true;
    }

    private function succeedMerged(NotificationExternalIntent $row, string $canonical): void
    {
        DB::transaction(function () use ($row, $canonical): void {
            $current = NotificationExternalIntent::query()->where('id', $row->id)->lockForUpdate()->first();
            if (! $current instanceof NotificationExternalIntent || $current->state !== 'submitting') {
                return;
            }
            $deliveryKey = hash('sha256', $current->delivery_key.'|'.$canonical);
            $already = NotificationExternalIntent::query()->where('caller_service', $current->caller_service)->where('delivery_key', $deliveryKey)->exists();
            if (! $already) {
                NotificationExternalIntent::query()->create([
                    'caller_service' => $current->caller_service,
                    'operation_id' => (string) Str::uuid7(),
                    'input_hash' => hash('sha256', 'successor:'.$current->id.':'.$canonical),
                    'delivery_key' => $deliveryKey,
                    'category' => $current->category,
                    'authorization_ref' => $current->authorization_ref,
                    'visibility_revision' => $current->visibility_revision,
                    'purpose' => $current->purpose,
                    'purpose_version' => $current->purpose_version,
                    'recipient_ids' => [$canonical],
                    'sensitive' => $current->sensitive,
                    'state' => 'pending',
                    'successor_of' => $current->id,
                ]);
            }
            $current->state = 'failed';
            $current->reason = 'merged';
            $current->save();
        });
    }

    private function saveIfSubmitting(string $id, string $state, ?string $reason): void
    {
        DB::transaction(function () use ($id, $state, $reason): void {
            $current = NotificationExternalIntent::query()->where('id', $id)->lockForUpdate()->first();
            if (! $current instanceof NotificationExternalIntent || $current->state !== 'submitting') {
                return;
            }
            $current->state = $state;
            $current->reason = $reason;
            $current->save();
        });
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
