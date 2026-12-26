<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Quotas;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\FundingCalendar;

final class ParentFamilyPoolService
{
    public function fund(Ref $parent, string $context, string $occurrence, string $quantity, DateTimeImmutable $from,
        bool $pack, FundingCalendar $calendar, callable $ensurePool, callable $issue): string
    {
        if ($parent->type !== 'parent' || $context !== 'home_homework') {
            throw new WireException(ErrorCode::Invalid);
        }
        $pool = $ensurePool($parent);
        $issue($pool, $occurrence, $parent, $quantity, $from, $pack ? null : $calendar->period($from)['end'], null, $pack ? 200 : 100);

        return $pool;
    }
}
