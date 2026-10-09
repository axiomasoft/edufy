<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Lifecycle;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Erasure\BillingRetainHandler;
use Billing\Application\Ports\Platform\DataLifecycleRegistry;

final class BillingLifecycleHandlers
{
    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        $registry->registerErasure(
            contour: 'bil_credit_entries',
            handler: BillingRetainHandler::class,
            models: [CreditEntry::class],
            retentionBasis: 'DP-08 §2.3: bil_credit_entries не трогается (append-only, инв. 2/53). Срок числом и норма НК/402-ФЗ/54-ФЗ вердиктом P0.13 не названы.',
        );

        $registry->registerErasure(
            contour: 'bil_financial_docs',
            handler: BillingRetainHandler::class,
            models: [Invoice::class, Payment::class],
            retentionBasis: 'P0.13/OQ-22: норма и срок хранения платёжных документов не названы. Структурно строки не удаляются (schema §0: erasure — tombstone). Это не юридический срок хранения.',
        );

        $registry->registerErasure(
            contour: 'bil_credit_accounts',
            handler: BillingRetainHandler::class,
            models: [CreditAccount::class],
            retentionBasis: 'P0.13 silent: анонимизация держателя против retain не выбрана. Счёт связан с append-only цепочкой инв. 2/53 и не удаляется. Это не юридический срок.',
        );
    }
}
