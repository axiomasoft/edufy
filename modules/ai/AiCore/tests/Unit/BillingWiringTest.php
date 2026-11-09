<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use AiCore\Infrastructure\Unavailable\CommerceEntitlementPort;
use AiCore\Infrastructure\Unavailable\CommerceReservationsUnavailable;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;

/** Real provider wiring: AI_COMMERCE_URL/_CREDENTIAL selects HttpBillingClient, otherwise the named unavailable adapters. */
final class BillingWiringTest extends ServiceTestCase
{
    private const PORTS = [
        CommerceReservations::class => CommerceReservationsUnavailable::class,
        CreditLedgerQuery::class => CommerceCreditLedgerQuery::class,
        EntitlementPort::class => CommerceEntitlementPort::class,
    ];

    /** @var array<string, string|false> */
    private array $commerceEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['AI_COMMERCE_URL', 'AI_COMMERCE_CREDENTIAL'] as $name) {
            $this->commerceEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->commerceEnv as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    public function test_unset_commerce_env_binds_the_unavailable_adapters(): void
    {
        foreach (self::PORTS as $port => $unavailable) {
            $adapter = $this->app->make($port);
            self::assertInstanceOf($unavailable, $adapter);
            try {
                match ($port) {
                    CommerceReservations::class => $adapter->reserve('01920000-0000-7000-8000-000000000002', 'school:01920000-0000-7000-8000-000000000001', 1, 'ai.run', 60),
                    CreditLedgerQuery::class => $adapter->entriesFor('01920000-0000-7000-8000-000000000011'),
                    EntitlementPort::class => $adapter->isAgentEnabled('01920000-0000-7000-8000-000000000001', 'homework_check'),
                };
                self::fail($port.' must refuse before IO.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('wire_not_configured', $error->reason);
            }
        }
    }

    public function test_incomplete_commerce_env_stays_a_refusal(): void
    {
        foreach ([
            ['https://commerce.invalid', 'short'],
            ['', str_repeat('a', 40)],
            ['https://commerce.invalid', ''],
        ] as [$url, $secret]) {
            putenv($url === '' ? 'AI_COMMERCE_URL' : 'AI_COMMERCE_URL='.$url);
            putenv($secret === '' ? 'AI_COMMERCE_CREDENTIAL' : 'AI_COMMERCE_CREDENTIAL='.$secret);
            self::assertInstanceOf(CommerceReservationsUnavailable::class, $this->app->make(CommerceReservations::class));
            self::assertInstanceOf(CommerceCreditLedgerQuery::class, $this->app->make(CreditLedgerQuery::class));
            self::assertInstanceOf(CommerceEntitlementPort::class, $this->app->make(EntitlementPort::class));
        }
    }

    public function test_configured_commerce_env_binds_http_billing_client_for_every_port(): void
    {
        putenv('AI_COMMERCE_URL=https://commerce.invalid');
        putenv('AI_COMMERCE_CREDENTIAL='.str_repeat('a', 40));
        foreach (['testing', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            foreach (array_keys(self::PORTS) as $port) {
                self::assertInstanceOf(HttpBillingClient::class, $this->app->make($port));
            }
        }
    }
}
