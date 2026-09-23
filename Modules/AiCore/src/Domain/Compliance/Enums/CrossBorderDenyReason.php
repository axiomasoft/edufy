<?php

declare(strict_types=1);

namespace AiCore\Domain\Compliance\Enums;

enum CrossBorderDenyReason: string
{
    case UnknownResidency = 'unknown_residency';
    case MissingRecipient = 'missing_recipient';
    case MissingNotification = 'missing_notification';
    case ReviewWindowOpen = 'review_window_open';
    case VerdictBlocksTransfer = 'verdict_blocks_transfer';
    case DpaDoesNotProhibitTraining = 'dpa_does_not_prohibit_training';
    case MissingConsent = 'missing_cross_border_consent';
    case SwitchOff = 'interactive_cross_border_switch_off';
    case CalendarUnavailable = 'production_calendar_unavailable';
}
