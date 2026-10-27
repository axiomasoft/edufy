<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Marketplace\Application\Ports\Moderation\ListingReportStatus;

/** open/confirmed moderation reports of a listing from the moderation owner (platform scope); fails closed. */
final readonly class HttpListingReportStatus implements ListingReportStatus
{
    public const string OPERATION = 'moderation.case_status.read';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function hasOpenReport(string $listingId): bool
    {
        return $this->ask('has_open_report', $listingId);
    }

    public function hasConfirmedViolation(string $listingId): bool
    {
        return $this->ask('has_confirmed_violation', $listingId);
    }

    private function ask(string $field, string $listingId): bool
    {
        $result = $this->client->call(self::OPERATION, ['subject_type' => 'listing', 'subject_id' => $listingId], ($this->context)('case_status.read', null));
        $answer = $result->ok() ? ($result->data['result'][$field] ?? null) : null;
        if (! is_bool($answer)) {
            throw new CapabilityUnavailable('commerce.'.self::OPERATION, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $answer;
    }
}
