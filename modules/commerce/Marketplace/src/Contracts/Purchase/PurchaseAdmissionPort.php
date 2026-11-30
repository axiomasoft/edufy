<?php

declare(strict_types=1);

namespace Marketplace\Contracts\Purchase;

interface PurchaseAdmissionPort
{
    public function admit(PurchaseAdmissionRequest $request): PurchaseAdmissionDecision;
}
