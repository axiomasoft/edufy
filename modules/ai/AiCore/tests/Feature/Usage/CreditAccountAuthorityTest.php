<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Contracts\Usage\ProviderMonetaryCostPort;
use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityPort;
use AiCore\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use AiCore\Infrastructure\Unavailable\CommerceEntitlementPort;
use AiCore\Infrastructure\Unavailable\CommerceReservationsUnavailable;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableProviderMonetaryCost;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableSchoolAiUsageReadAuthority;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;

uses(ServiceTestCase::class);

it('keeps Commerce and Billium/Azguard ports fail-closed when external endpoints are not configured', function (): void {
    $savedUrl = getenv('AI_COMMERCE_URL');
    $savedSecret = getenv('AI_COMMERCE_CREDENTIAL');
    try {
        putenv('AI_COMMERCE_URL');
        putenv('AI_COMMERCE_CREDENTIAL');

        expect(app(CommerceReservations::class))->toBeInstanceOf(CommerceReservationsUnavailable::class)
            ->and(app(CreditLedgerQuery::class))->toBeInstanceOf(CommerceCreditLedgerQuery::class)
            ->and(app(EntitlementPort::class))->toBeInstanceOf(CommerceEntitlementPort::class)
            ->and(app(SchoolAiUsageReadAuthorityPort::class))->toBeInstanceOf(UnavailableSchoolAiUsageReadAuthority::class)
            ->and(app(ProviderMonetaryCostPort::class))->toBeInstanceOf(UnavailableProviderMonetaryCost::class);

        expect(fn () => app(CommerceReservations::class)->reserve('op-1', 'school:1', 100, 'ai.run_execution', 60))
            ->toThrow(CapabilityUnavailable::class);
    } finally {
        putenv($savedUrl === false ? 'AI_COMMERCE_URL' : 'AI_COMMERCE_URL='.$savedUrl);
        putenv($savedSecret === false ? 'AI_COMMERCE_CREDENTIAL' : 'AI_COMMERCE_CREDENTIAL='.$savedSecret);
    }
});
