<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Moderation;

use Closure;
use Contingent\Contracts\PrescreenPort;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/**
 * C1.1: the staff-vetting prescreen is requested from the moderation owner (moderation.prescreen.request, C5.1). The
 * request carries the verification snapshot and its hash; moderation never reads school tables. A failed or malformed
 * call fails closed (CapabilityUnavailable) before the vetting machine moves: no verdict, no transition.
 */
final readonly class HttpPrescreenPort implements PrescreenPort
{
    public const string OPERATION = 'moderation.prescreen.request';

    private const array VERDICTS = ['allowed' => 'allow', 'held' => 'hold', 'rejected' => 'reject'];

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function start(array $verification): array
    {
        $id = $verification['id'] ?? null;
        $schoolId = $verification['school_id'] ?? null;
        if (! is_string($id) || ! is_string($schoolId)) {
            throw new CapabilityUnavailable('school.moderation.prescreen.request', 'moderation', 'wire:contract_violation:missing_subject');
        }
        $body = json_encode(['documents' => $verification['documents'] ?? null, 'school_staff_id' => $verification['school_staff_id'] ?? null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $result = $this->client->call(self::OPERATION, [
            'owner' => 'school',
            'object_type' => 'staff_verification',
            'object_id' => $id,
            'object_revision' => 0,
            'content_hash' => hash('sha256', $body),
            'snapshot' => ['body' => $body],
            'age_band' => 'adult',
            'surface' => 'tenant_default',
            'minor_surface' => false,
            'school_id' => $schoolId,
        ], ($this->context)('prescreen.request', $schoolId));
        $data = $result->ok() ? ($result->data['result'] ?? null) : null;
        $verdict = is_array($data) ? (self::VERDICTS[$data['verdict'] ?? ''] ?? null) : null;
        if (! is_array($data) || $verdict === null || ! is_string($data['prescreen_id'] ?? null)) {
            throw new CapabilityUnavailable('school.moderation.prescreen.request', 'moderation',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        $out = ['verdict' => $verdict, 'request_id' => $data['prescreen_id'], 'reasons' => array_values(array_filter((array) ($data['reasons'] ?? []), 'is_string'))];
        if (is_string($data['held_id'] ?? null)) {
            $out['case_id'] = $data['held_id'];
        }
        if (is_string($data['content_out'] ?? null)) {
            $out['content_out'] = $data['content_out'];
        }

        return $out;
    }
}
