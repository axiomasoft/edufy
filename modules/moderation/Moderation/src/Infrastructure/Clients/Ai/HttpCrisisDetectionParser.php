<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\Ai;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisDetectionResult;

/** Stateless owner parsing; it grants no task access and cannot create a crisis report. */
final readonly class HttpCrisisDetectionParser implements CrisisDetectionParser
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function parse(array $output): CrisisDetectionResult
    {
        $operation = 'ai.crisis_detection_parser.parse';
        $key = $this->tenant->key();
        if ($key->type !== 'school') {
            throw new CapabilityUnavailable($operation, 'ai', 'wire:forbidden:not_applied');
        }
        if (DB::transactionLevel() !== 0) {
            throw new CapabilityUnavailable($operation, 'ai', 'wire:unavailable:not_applied');
        }
        $reply = $this->client->call($operation, ['output' => $output], new CallContext(
            CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'ai', 'id' => $key->id, 'purpose' => 'crisis_detection_parser.parse'],
        ));
        if (! $reply->ok() || $reply->pending()) {
            throw new CapabilityUnavailable($operation, 'ai', 'wire:'.($reply->error?->value ?? 'incomplete_reply').':'.$reply->outcome->value);
        }

        $result = $reply->data['result'];

        return new CrisisDetectionResult($result['detected'], $result['category'], (float) $result['confidence'], $result['excerpt']);
    }
}
