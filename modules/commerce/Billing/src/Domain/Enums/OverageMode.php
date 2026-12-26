<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

/** Behavior applied when a metered AI credit budget is exhausted. */
enum OverageMode: string
{
    case HardStop = 'hard_stop';
    case PromptTopup = 'prompt_topup';
    case Postpaid = 'postpaid';
    case RequestMinistryQuota = 'request_ministry_quota';

    /** @return list<string> */
    #[\NoDiscard]
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
