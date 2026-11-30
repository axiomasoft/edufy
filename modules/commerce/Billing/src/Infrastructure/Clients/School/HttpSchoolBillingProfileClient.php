<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Clients\School;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;

final readonly class HttpSchoolBillingProfileClient
{
    public function __construct(private WireClient $wire) {}

    public function billingProfile(string $schoolId): array
    {
        return $this->read('school.billing_profile.read', $schoolId);
    }

    public function structure(string $schoolId): array
    {
        return $this->read('school.structure.read', $schoolId, ['include' => ['school']]);
    }

    public function actorContext(string $schoolId, string $actorId, string $purpose): array
    {
        return $this->read('school.actor_context.resolve', $schoolId, [
            'actor_id' => $actorId, 'permissions' => [], 'purpose' => $purpose,
        ]);
    }

    public function enrollment(string $schoolId, string $actorId): array
    {
        return $this->read('school.enrollment.verify', $schoolId, ['student_ids' => [$actorId]]);
    }

    private function read(string $operation, string $schoolId, array $payload = []): array
    {
        $purpose = substr($operation, strlen('school.'));
        if (DB::connection()->transactionLevel() > 0) {
            throw new CapabilityUnavailable($operation, 'school', 'wire.in_transaction');
        }
        $reply = $this->wire->call($operation, ['school_id' => $schoolId] + $payload, new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['owner' => 'school', 'type' => 'school', 'id' => $schoolId, 'purpose' => $purpose],
        ));
        if (! $reply->ok() || $reply->pending()) {
            throw new CapabilityUnavailable($operation, 'school', $reply->details[0]['reason'] ?? 'wire.unavailable');
        }

        return $reply->data['result'];
    }
}
