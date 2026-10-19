<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\School;

use Closure;
use Clubs\Application\Ports\School\SchoolIntervals;
use DateTimeInterface;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

final readonly class HttpSchoolIntervals implements SchoolIntervals
{
    private const string CAPABILITY = 'academy.school.intervals.check';

    /** @param Closure(string, string): CallContext $context school id, purpose */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function overlaps(string $schoolId, array $intervals): array
    {
        if ($intervals === []) {
            return [];
        }
        $result = $this->client->call('school.intervals.check', ['intervals' => array_map(fn (array $i): array => [
            'student_id' => $i['student_id'],
            'starts_at' => $i['starts_at']->format(DateTimeInterface::RFC3339),
            'ends_at' => $i['ends_at']->format(DateTimeInterface::RFC3339),
        ], $intervals)], ($this->context)($schoolId, 'intervals.check'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
        $rows = is_array($result->data) ? ($result->data['result']['outcomes'] ?? null) : null;
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_int($row['index'] ?? null) && is_bool($row['overlaps'] ?? null)) {
                $out[$row['index']] = $row['overlaps'];
            }
        }
        if (count($out) !== count($intervals) || array_diff_key($intervals, $out) !== []) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:contract_violation:unknown');
        }
        ksort($out);

        return array_values($out);
    }
}
