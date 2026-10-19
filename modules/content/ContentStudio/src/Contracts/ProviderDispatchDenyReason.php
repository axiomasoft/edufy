<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

enum ProviderDispatchDenyReason: string
{
    case CrossBorderBlocked = 'cross_border_blocked';
    case ProviderNotConfigured = 'provider_not_configured';
}
