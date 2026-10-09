<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Support\Facades\DB;
use Billing\Application\Ports\Platform\SettingsPort;

final readonly class OverdueInvoiceChecker
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function blocksNewAi(string $accountId): bool
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.gate.overdueinvoicechecker.blocksNewAi');
        if (\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.overdue_policy') !== 'block_new_ai') {
            return false;
        }

        $holder = CreditAccount::query()->whereKey($accountId)->first(['holder_type', 'holder_id']);
        if ($holder === null) {
            return false;
        }

        return DB::table('bil_invoices')
            ->where('customer_type', $holder->holder_type)
            ->where('customer_id', $holder->holder_id)
            ->where('status', InvoiceStatus::Overdue->value)
            ->exists();
    }
}
