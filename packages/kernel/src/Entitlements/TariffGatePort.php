<?php

declare(strict_types=1);

namespace Edufy\Kernel\Entitlements;

interface TariffGatePort
{
    #[\NoDiscard]
    public function check(EntitlementCheckRequest $request): EntitlementDecision;
}
