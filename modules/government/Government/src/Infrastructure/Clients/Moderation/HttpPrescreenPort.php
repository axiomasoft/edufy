<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\Moderation\CurrentPrescreen;
use Government\Application\Ports\School\PrescreenPort;
use Government\Application\Vetting\VettingOwnerReads;
use Illuminate\Support\Str;

/**
 * C2.1: the ministry-vetting prescreen is requested from the moderation owner (moderation.prescreen.request, served
 * since C5.1) with the verification snapshot and its hash. Current active human holds retain their request/case IDs
 * even while incomplete. Other verdicts must be complete; malformed or stale replies fail closed. A hold never
 * completes the vetting prescreen or authorizes approval.
 */
final readonly class HttpPrescreenPort implements CurrentPrescreen, PrescreenPort
{
    public const string OPERATION = 'moderation.prescreen.request';

    private const array VERDICTS = ['allowed' => 'allow', 'held' => 'hold', 'rejected' => 'reject'];

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function start(array $verification): array
    {
        VettingOwnerReads::outsideTransaction();
        $id = $verification['id'] ?? null;
        if (! is_string($id)) {
            throw $this->unavailable('contract_violation:missing_subject');
        }
        $revision = $verification['basis_revision'] ?? null;
        if (! is_int($revision) || $revision < 0) {
            throw $this->unavailable('contract_violation:missing_basis_revision');
        }
        $context = ($this->context)('prescreen.request');
        if (array_key_exists('request_id', $verification)) {
            if (! is_string($verification['request_id']) || ! Str::isUuid($verification['request_id'])) {
                throw $this->unavailable('contract_violation:missing_request_id');
            }
            // The local prescreen state persists this ID before IO; a resumed request keeps the same remote intent.
            $context = new CallContext($verification['request_id'], $context->correlationId, $context->scope,
                $context->actorCredential, $context->causationId, $context->expectedRevision, $context->reason);
        }
        $body = json_encode(['content' => $verification['content'] ?? null, 'media' => $verification['media'] ?? []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $result = $this->client->call(self::OPERATION, [
            'owner' => 'government',
            'object_type' => 'ministry_staff_verification',
            'object_id' => $id,
            'object_revision' => $revision,
            'content_hash' => hash('sha256', $body),
            'snapshot' => ['body' => $body],
            'age_band' => 'adult',
            'surface' => 'tenant_default',
            'minor_surface' => false,
            'school_id' => null,
        ], $context);
        $data = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_array($data)) {
            throw $this->unavailable(($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        $verdict = self::VERDICTS[$data['verdict'] ?? ''] ?? null;
        if ($verdict === null || ! is_string($data['prescreen_id'] ?? null) || ! Str::isUuid($data['prescreen_id'])
            || ($verdict !== 'hold' && ($data['complete'] ?? false) !== true)
            || ($data['current'] ?? false) !== true || ($data['status'] ?? null) !== 'active'
            || ($data['object_revision'] ?? null) !== $revision
            || ($verdict === 'hold' && (! is_string($data['held_id'] ?? null) || ! Str::isUuid($data['held_id'])))) {
            throw $this->unavailable('incomplete_or_stale_verdict');
        }
        $out = ['verdict' => $verdict, 'request_id' => $data['prescreen_id'], 'reasons' => array_values(array_filter((array) ($data['reasons'] ?? []), 'is_string'))];
        if (is_string($data['held_id'] ?? null)) {
            $out['case_id'] = $data['held_id'];
        }

        return $out;
    }

    public function current(array $verification): array
    {
        VettingOwnerReads::outsideTransaction();
        $request = $verification['request_id'] ?? null;
        $revision = $verification['basis_revision'] ?? null;
        $case = $verification['case_id'] ?? null;
        if (! is_string($request) || ! Str::isUuid($request) || ! is_int($revision) || $revision < 0
            || ($case !== null && (! is_string($case) || ! Str::isUuid($case)))) {
            throw $this->unavailable('missing_current_binding');
        }
        $result = $this->client->call('moderation.prescreen.status', ['prescreen_id' => $request], ($this->context)('prescreen.status'));
        $data = $result->ok() ? ($result->data['result'] ?? null) : null;
        $verdict = is_array($data) ? (self::VERDICTS[$data['verdict'] ?? ''] ?? null) : null;
        if ($verdict === null || ($data['prescreen_id'] ?? null) !== $request
            || ($data['object_revision'] ?? null) !== $revision || ($data['held_id'] ?? null) !== $case
            || ($data['current'] ?? false) !== true || ($data['status'] ?? null) !== 'active'
            || ($verdict !== 'hold' && ($data['complete'] ?? false) !== true)
            || ($verdict === 'hold' && $case === null)) {
            throw new CapabilityUnavailable('government.moderation.prescreen.status', 'moderation', 'wire:incomplete_or_stale_verdict');
        }

        return ['verdict' => $verdict, 'request_id' => $request, 'reasons' => $data['reasons']]
            + ($case === null ? [] : ['case_id' => $case]);
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('government.moderation.prescreen.request', 'moderation', 'wire:'.$reason);
    }
}
