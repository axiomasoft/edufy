<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Moderation\PrescreenGate;

/**
 * The synchronous required prescreen of community content through moderation.prescreen.request. The request
 * carries the content snapshot and its sha256, so moderation never reads community tables. The verdict is mapped to
 * the port shape: allowed -> published, held -> held (exposure waits for the human queue), rejected -> rejected.
 */
final readonly class HttpPrescreenGate implements PrescreenGate
{
    public const string OPERATION = 'moderation.prescreen.request';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function screen(array $request): array
    {
        $this->requireNoTransaction();
        if (array_key_exists('object_revision', $request) && $request['object_revision'] !== 1) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'immutable_proposal_revision_required');
        }
        $body = self::text($request['body'] ?? '');
        $school = is_string($request['school_id'] ?? null) ? $request['school_id'] : null;
        $type = strtolower(preg_replace('/[^a-z0-9_]/i', '_', self::text($request['subject_type'] ?? 'message')) ?? 'message');
        $payload = [
            'owner' => 'community',
            'object_type' => preg_match('/^[a-z]/', $type) === 1 ? substr($type, 0, 60) : 'message',
            'object_id' => substr(self::text($request['request_id'] ?? $request['content_ref'] ?? ''), 0, 64),
            'object_revision' => 1,
            // A new immutable proposal has revision 1; Moderation selects its current policy.
            'content_hash' => hash('sha256', $body),
            'snapshot' => ['body' => $body],
            'age_band' => self::text($request['age_band'] ?? 'unknown'),
            'surface' => self::text($request['surface'] ?? 'unknown'),
            'minor_surface' => (bool) ($request['minor_surface'] ?? true),
            'school_id' => $school,
        ];
        $result = $this->client->call(self::OPERATION, $payload, ($this->context)('prescreen.request', $school));
        $view = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($view) || ! is_string($view['verdict'] ?? null)) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        if (($view['status'] ?? null) !== 'active' || ($view['current'] ?? null) !== true
            || ($view['object_revision'] ?? null) !== $payload['object_revision']
            || ! is_int($view['policy_version'] ?? null) || $view['policy_version'] < 1
            || ($view['complete'] ?? null) !== ($view['verdict'] !== 'held')) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'wire:invalid_verdict');
        }

        $mapped = [
            'state' => match ($view['verdict']) {
                'allowed' => 'published',
                'rejected' => 'rejected',
                default => 'held',
            },
            'case_id' => self::text($view['prescreen_id'] ?? null),
            'reasons' => self::reasons($view['reasons'] ?? []),
        ];
        if ($view['verdict'] === 'allowed') {
            $mapped['published_body'] = self::text($view['content_out'] ?? $body);
        }
        if (is_string($request['request_id'] ?? null)) {
            $mapped['request_id'] = $request['request_id'];
        }

        return $mapped;
    }

    public function resolveHeld(array $resolution): array
    {
        $this->requireNoTransaction();
        $school = is_string($resolution['school_id'] ?? null) ? $resolution['school_id'] : null;
        $result = $this->client->call('moderation.prescreen_gate.resolve_held', ['resolution' => $resolution], ($this->context)('prescreen_gate.resolve_held', $school));
        $mapped = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($mapped) || ! is_string($mapped['state'] ?? null)) {
            throw new CapabilityUnavailable('community.moderation.prescreen_gate.resolve_held', 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        $view = ['state' => $mapped['state']];
        if (isset($mapped['published_body'])) {
            $view['published_body'] = self::text($mapped['published_body']);
        }
        if (isset($mapped['reasons'])) {
            $view['reasons'] = self::reasons($mapped['reasons']);
        }

        return $view;
    }

    /** Availability/current custody check only. Human release authority remains in owning Messenger. */
    public function assertCurrentHeld(string $prescreenId, ?string $school): void
    {
        $this->requireNoTransaction();
        $result = $this->client->call('moderation.prescreen.status', ['prescreen_id' => $prescreenId],
            ($this->context)('prescreen.status', $school));
        $view = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($view) || ($view['prescreen_id'] ?? null) !== $prescreenId
            || ($view['status'] ?? null) !== 'active' || ($view['current'] ?? null) !== true
            || ($view['verdict'] ?? null) !== 'held' || ($view['complete'] ?? null) !== false
            || ($view['object_revision'] ?? null) !== 1
            || ! is_int($view['policy_version'] ?? null) || $view['policy_version'] < 1) {
            throw new CapabilityUnavailable('community.moderation.prescreen.status', 'moderation', 'current_held_verdict_required');
        }
    }

    private function requireNoTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'owner_io_requires_no_transaction');
        }
    }

    private static function text(mixed $value): string
    {
        if (! is_string($value)) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'wire:invalid_text');
        }

        return $value;
    }

    /** @return list<string> */
    private static function reasons(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'wire:invalid_reasons');
        }
        $reasons = [];
        foreach ($value as $reason) {
            $reasons[] = self::text($reason);
        }

        return $reasons;
    }
}
