<?php

declare(strict_types=1);

namespace Billing\Contracts;

use Billing\Contracts\Fulfillment\RefundPreAuthReceipt;
use Billing\Contracts\Fulfillment\RefundPreAuthRequest;

interface RefundAuthorizationPort
{
    public function preAuthorizeAndFreezeRefund(RefundPreAuthRequest $request): RefundPreAuthReceipt;

    public function releaseFreeze(string $freezeToken, string $reason): void;
}
