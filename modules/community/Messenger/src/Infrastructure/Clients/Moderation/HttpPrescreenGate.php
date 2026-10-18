<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Messenger\Application\Ports\Moderation\PrescreenGate;

/**
 * C5.1: the synchronous required prescreen of community content through moderation.prescreen.request. The request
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
        $body = (string) ($request['body'] ?? '');
        $school = is_string($request['school_id'] ?? null) ? $request['school_id'] : null;
        $type = strtolower((string) preg_replace('/[^a-z0-9_]/i', '_', (string) ($request['subject_type'] ?? 'message')));
        $payload = [
            'owner' => 'community',
            'object_type' => preg_match('/^[a-z]/', $type) === 1 ? substr($type, 0, 60) : 'message',
            'object_id' => substr((string) ($request['request_id'] ?? $request['content_ref'] ?? ''), 0, 64),
            'object_revision' => 1,
            'policy_version' => 1,
            'content_hash' => hash('sha256', $body),
            'snapshot' => ['body' => $body],
            'age_band' => (string) ($request['age_band'] ?? 'unknown'),
            'surface' => (string) ($request['surface'] ?? 'unknown'),
            'minor_surface' => (bool) ($request['minor_surface'] ?? true),
            'school_id' => $school,
        ];
        $result = $this->client->call(self::OPERATION, $payload, ($this->context)('prescreen.request', $school));
        $view = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_array($view) || ! is_string($view['verdict'] ?? null)) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        if (($view['status'] ?? null) !== 'active' || ($view['current'] ?? null) !== true
            || ($view['object_revision'] ?? null) !== $payload['object_revision']
            || ($view['policy_version'] ?? null) !== $payload['policy_version']
            || ($view['complete'] ?? null) !== ($view['verdict'] !== 'held')) {
            throw new CapabilityUnavailable('community.'.self::OPERATION, 'moderation', 'wire:invalid_verdict');
        }

        return array_filter([
            'state' => match ($view['verdict']) {
                'allowed' => 'published',
                'rejected' => 'rejected',
                default => 'held',
            },
            'published_body' => $view['verdict'] === 'allowed' ? ($view['content_out'] ?? $body) : null,
            'request_id' => is_string($request['request_id'] ?? null) ? $request['request_id'] : null,
            'reasons' => $view['reasons'] ?? [],
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function resolveHeld(array $resolution): array
    {
        $school = is_string($resolution['school_id'] ?? null) ? $resolution['school_id'] : null;
        $result = $this->client->call('moderation.prescreen_gate.resolve_held', ['resolution' => $resolution], ($this->context)('prescreen_gate.resolve_held', $school));
        $mapped = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_array($mapped) || ! is_string($mapped['state'] ?? null)) {
            throw new CapabilityUnavailable('community.moderation.prescreen_gate.resolve_held', 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $mapped;
    }
}
