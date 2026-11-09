<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Clients\Moderation;

use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;
use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** open moderation report count of one school from the moderation owner (school scope); no moderation SQL. */
final readonly class HttpSchoolModerationAnalyticsReader implements SchoolModerationAnalyticsReader
{
    public const string OPERATION = 'moderation.case_status.read';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function openReportCount(string $schoolId): int
    {
        $result = $this->client->call(self::OPERATION, ['subject_type' => 'school', 'subject_id' => $schoolId], ($this->context)('case_status.read', $schoolId));
        $count = $result->ok() ? ($result->data['result']['open_report_count'] ?? null) : null;
        if (! is_int($count) || $count < 0) {
            throw new CapabilityUnavailable('school.moderation.school_moderation_analytics_reader.openReportCount', 'moderation',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $count;
    }
}
