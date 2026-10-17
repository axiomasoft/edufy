<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Billing\Application\Gate\CheckOverdueInvoices;
use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Infrastructure\Composition\OwnerAdmission;

final readonly class OverdueInvoiceChecker
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function blocksNewAi(string $accountId): bool
    {
        OwnerAdmission::require('commerce.infrastructure.gate.overdueinvoicechecker.blocksNewAi');

        return (new CheckOverdueInvoices(settings: OwnerAdmission::resolve($this->settings, SettingsPort::class)))
            ->blocksNewAi(accountId: $accountId);
    }
}
