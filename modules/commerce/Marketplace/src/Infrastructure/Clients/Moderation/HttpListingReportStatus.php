<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Marketplace\Application\Ports\Moderation\ListingReportStatus;

/** C5.1: open/confirmed moderation reports of a listing from the moderation owner (platform scope); fails closed. */
final readonly class HttpListingReportStatus implements ListingReportStatus
{
    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function hasOpenReport(string $listingId): bool
    {
        return $this->ask('moderation.listing_report_status.has_open_report', $listingId);
    }

    public function hasConfirmedViolation(string $listingId): bool
    {
        return $this->ask('moderation.listing_report_status.has_confirmed_violation', $listingId);
    }

    private function ask(string $operation, string $listingId): bool
    {
        $result = $this->client->call($operation, ['listing_id' => $listingId], ($this->context)('listing_report_status', null));
        $answer = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_bool($answer)) {
            throw new CapabilityUnavailable('commerce.'.$operation, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $answer;
    }
}
