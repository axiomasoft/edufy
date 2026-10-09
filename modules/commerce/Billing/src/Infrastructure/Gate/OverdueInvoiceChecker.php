<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class OverdueInvoiceChecker
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function blocksNewAi(string $accountId): bool
    {
        OwnerAdmission::require('commerce.infrastructure.gate.overdueinvoicechecker.blocksNewAi');
        if (OwnerAdmission::resolve($this->settings, SettingsPort::class)->resolve(key: 'billing.overdue_policy') !== 'block_new_ai') {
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
