<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Invoice;

/** The adopted overdue policy uses only Billing holder facts and the declared settings port. */
final readonly class CheckOverdueInvoices
{
    public function __construct(private SettingsPort $settings) {}

    public function blocksNewAi(string $accountId): bool
    {
        if ($this->settings->resolve(key: 'billing.overdue_policy') !== 'block_new_ai') {
            return false;
        }

        $holder = CreditAccount::query()->whereKey($accountId)->first(['holder_type', 'holder_id']);
        if ($holder === null) {
            return false;
        }

        return Invoice::query()
            ->where('customer_type', $holder->holder_type)
            ->where('customer_id', $holder->holder_id)
            ->where('status', InvoiceStatus::Overdue->value)
            ->exists();
    }
}
