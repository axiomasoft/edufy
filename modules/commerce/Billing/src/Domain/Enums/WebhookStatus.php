<?php

declare(strict_types=1);

namespace Billing\Domain\Enums;

enum WebhookStatus: string
{
    case Received = 'received';
    case Processed = 'processed';
    case Retryable = 'retryable';
    case Failed = 'failed';
}
