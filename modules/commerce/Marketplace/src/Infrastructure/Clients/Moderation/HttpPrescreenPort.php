<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;
use Marketplace\Application\Ports\Moderation\PrescreenPort;

/** Submission metadata goes directly to Moderation in platform scope; failures never produce an allowance. */
final readonly class HttpPrescreenPort implements PrescreenPort
{
    public const string OPERATION = 'moderation.prescreen.request';

    private const array VERDICTS = ['allowed' => 'allow', 'held' => 'hold', 'rejected' => 'reject'];

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function start(array $verification): array
    {
        $id = $verification['id'] ?? null;
        $listingId = $verification['listing_id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id) || ! is_string($listingId) || ! Str::isUuid($listingId)) {
            throw $this->unavailable('contract_violation:missing_subject');
        }
        // A submission has no revision column. Its submitted metadata is the initial object revision.
        $body = json_encode(['id' => $id, 'listing_id' => $listingId, 'subject_type' => 'mkt_submissions'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $context = ($this->context)('prescreen.request', null);
        // The submission ID was persisted before IO and binds this immutable metadata across a restart.
        $context = new CallContext($id, $context->correlationId, $context->scope,
            $context->actorCredential, $context->causationId, $context->expectedRevision, $context->reason);
        $result = $this->client->call(self::OPERATION, [
            'owner' => 'commerce',
            'object_type' => 'mkt_submissions',
            'object_id' => $id,
            'object_revision' => 0,
            'content_hash' => hash('sha256', $body),
            'snapshot' => ['body' => $body],
            'age_band' => 'unknown',
            'surface' => 'unknown',
            'minor_surface' => true,
            'school_id' => null,
        ], $context);
        $data = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_array($data)) {
            throw $this->unavailable(($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        $verdict = self::VERDICTS[$data['verdict'] ?? ''] ?? null;
        if ($verdict === null || ($data['status'] ?? null) !== 'active' || ($data['current'] ?? false) !== true
            || ($data['object_revision'] ?? null) !== 0
            || ($verdict !== 'hold' && ($data['complete'] ?? false) !== true)
            || ($verdict === 'hold' && ! is_string($data['held_id'] ?? null))) {
            throw $this->unavailable('incomplete_or_stale_verdict');
        }
        $out = ['verdict' => $verdict, 'request_id' => $data['prescreen_id'], 'reasons' => $data['reasons']];
        if (is_string($data['held_id'] ?? null)) {
            $out['case_id'] = $data['held_id'];
        }
        if (is_string($data['content_out'] ?? null)) {
            $out['content_out'] = $data['content_out'];
        }

        return $out;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('commerce.'.self::OPERATION, 'moderation', 'wire:'.$reason);
    }
}
