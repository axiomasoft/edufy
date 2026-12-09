<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Clients\Government;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;

final readonly class HttpGovernmentJurisdictionClient
{
    public function __construct(private WireClient $wire) {}

    public function authority(string $schoolId): ?string
    {
        $operation = 'government.jurisdictions.read';
        if (DB::connection()->transactionLevel() > 0) {
            throw new CapabilityUnavailable($operation, 'government', 'wire.in_transaction');
        }
        $reply = $this->wire->call($operation, ['school_id' => $schoolId], new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['owner' => 'government', 'type' => 'school', 'id' => $schoolId, 'purpose' => 'jurisdictions.read'],
        ));
        if (! $reply->ok() || $reply->pending()) {
            throw new CapabilityUnavailable($operation, 'government', $reply->details[0]['reason'] ?? 'wire.unavailable');
        }

        return $reply->data['result']['authority_id'];
    }
}
