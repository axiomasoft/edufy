<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Clients\Moderation;

use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;
use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** C5.1: open moderation report count of one school from the moderation owner (school scope); no moderation SQL. */
final readonly class HttpSchoolModerationAnalyticsReader implements SchoolModerationAnalyticsReader
{
    public const string OPERATION = 'moderation.school_moderation_analytics_reader.open_report_count';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function openReportCount(string $schoolId): int
    {
        $result = $this->client->call(self::OPERATION, ['school_id' => $schoolId], ($this->context)('analytics.open_report_count', $schoolId));
        $count = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_int($count)) {
            throw new CapabilityUnavailable('school.moderation.school_moderation_analytics_reader.openReportCount', 'moderation',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $count;
    }
}
