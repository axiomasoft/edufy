<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Lifecycle;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Erasure\BillingRetainHandler;
use Platform\Contracts\DataLifecycleRegistry;

final class BillingLifecycleHandlers
{
    public static function register(DataLifecycleRegistry $registry): void
    {
        $registry->registerErasure(
            contour: 'bil_credit_entries',
            handler: BillingRetainHandler::class,
            models: [CreditEntry::class],
            retentionBasis: 'DP-08 §2.3, инв. 2/53: неизменяемый финансовый учёт.',
        );

        $registry->registerErasure(
            contour: 'bil_financial_docs',
            handler: BillingRetainHandler::class,
            models: [Invoice::class, Payment::class],
            retentionBasis: 'P0.13 / ст. 29 402-ФЗ: первичные учётные документы и платёжные доказательства хранятся не менее срока налогового учёта.',
        );

        $registry->registerErasure(
            contour: 'bil_credit_accounts',
            handler: BillingRetainHandler::class,
            models: [CreditAccount::class],
            retentionBasis: 'DP-08 §2.3, инв. 2/53: держатель счёта связан с неизменяемым финансовым учётом.',
        );
    }
}
