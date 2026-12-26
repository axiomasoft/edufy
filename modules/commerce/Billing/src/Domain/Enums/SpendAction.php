<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

/** Metered Tariffler actions that consume quota and require fresh authority heartbeat. */
enum SpendAction: string
{
    case ReserveUsage = 'reserve_usage';
    case AuthorizeDispatch = 'authorize_dispatch';
    case SettleUsage = 'settle_usage';
    case RecordUsage = 'record_usage';
    case CorrectUsage = 'correct_usage';

    /** @return list<string> */
    #[\NoDiscard]
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
