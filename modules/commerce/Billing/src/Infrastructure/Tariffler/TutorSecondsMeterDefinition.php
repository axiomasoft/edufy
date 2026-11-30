<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use InvalidArgumentException;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Funding\MinorUnits;

final class TutorSecondsMeterDefinition implements MeterDefinition
{
    public function id(): string
    {
        return 'tutor.seconds';
    }

    public function version(): string
    {
        return 'v1';
    }

    public function describe(): array
    {
        return [
            'unit' => 'second',
            'scale' => 0,
            'aggregation' => MeterAggregation::Additive,
            'dimension_schema' => [
                'seconds' => ['type' => 'string', 'pattern' => '^(0|[1-9][0-9]{0,37})$'],
            ],
        ];
    }

    public function validate(array $fact): void
    {
        $this->seconds($fact);
    }

    public function estimate(array $upperBounds, array $params): string
    {
        return $this->seconds($upperBounds);
    }

    public function measure(array $confirmedBreakdown, array $params): string
    {
        return $this->seconds($confirmedBreakdown);
    }

    private function seconds(array $fact): string
    {
        if (array_keys($fact) !== ['seconds'] || ! is_string($fact['seconds'])) {
            throw new InvalidArgumentException('Tutor usage requires a canonical seconds quantity.');
        }

        return MinorUnits::validate($fact['seconds']);
    }
}
