<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;

final readonly class HttpClubVettingAudienceReader implements ClubVettingAudienceReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array
    {
        $scope = $this->tenant->key();
        $result = $this->client->call('school.audience.resolve', [
            'school_id' => $scope->id, 'selector' => 'club_vetting_recipients',
            'club_vetting' => ['verification_id' => $verificationId, 'status' => $status, 'resolution_kind' => $resolutionKind],
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => $scope->type, 'owner' => 'school', 'id' => $scope->id, 'purpose' => 'audience.resolve',
        ]));
        $ids = $result->data['result']['actor_ids'] ?? null;
        if (! $result->ok() || $result->pending() || ($result->data['result']['complete'] ?? null) !== true
            || ! is_array($ids) || ! array_is_list($ids)) {
            throw new CapabilityUnavailable('notifications.academy.club_vetting_audience_reader.recipientIds', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $ids;
    }
}
