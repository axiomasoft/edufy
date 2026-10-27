<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Messenger\Application\Ports\Moderation\ActiveComplaintReader;
use Throwable;

/**
 * Whether a moderation report still holds retention of a community row. The scope is the current tenant of the
 * retention run (the school of the row, or platform). Any failure is a failed hold lookup: the row is never purged.
 */
final readonly class HttpActiveComplaintReader implements ActiveComplaintReader
{
    public const string OPERATION = 'moderation.case_status.read';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context, private TenantContext $tenant) {}

    public function isActive(string $reportId): bool
    {
        try {
            $school = $this->tenant->key()->storedId();
        } catch (Throwable) {
            $school = null;
        }
        $result = $this->client->call(self::OPERATION, ['subject_type' => 'report', 'subject_id' => $reportId], ($this->context)('case_status.read', $school));
        $answer = $result->ok() ? ($result->data['result']['active'] ?? null) : null;
        if (! is_bool($answer)) {
            throw new RetentionHoldLookupFailed(self::OPERATION.': wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $answer;
    }
}
