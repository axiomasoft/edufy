<?php

declare(strict_types=1);

namespace Analytics\Tests\Unit;

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Infrastructure\Clients\Commerce\HttpCreditLedger;
use Analytics\Infrastructure\Unavailable\CommerceCreditAccountResolver;
use Analytics\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use LogicException;

/** SCHOOL_COMMERCE_URL/_CREDENTIAL selects HttpCreditLedger; an empty endpoint stays a refusal. */
final class CommerceIntegrationPreparationTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const ACCOUNT = '01920000-0000-7000-8000-000000000011';

    private const PORTS = [CreditAccountResolver::class, CreditLedgerQuery::class];

    /** @var array<string, string|false> */
    private array $commerceEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['SCHOOL_COMMERCE_URL', 'SCHOOL_COMMERCE_CREDENTIAL'] as $name) {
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

    public function test_manifest_keeps_the_live_reads_and_drops_the_retired_operations(): void
    {
        $manifest = json_decode((string) file_get_contents($this->root().'/apps/school/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $contracts = json_decode((string) file_get_contents($this->root().'/contracts/commerce/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        $operations = array_column($contracts['operations'], null, 'id');
        foreach (['commerce.credit_accounts.resolve', 'commerce.ledger.read'] as $id) {
            self::assertContains($id, $manifest['consumes']['http']);
            self::assertNotEmpty(array_filter($operations[$id]['ports'], fn (array $port): bool => $port['consumer_service'] === 'school'
                && $port['consumer_module'] === 'Analytics' && in_array($port['port'], self::PORTS, true)));
        }
        foreach (['commerce.credit_account_resolver.resolve', 'commerce.credit_ledger_query.entries_for'] as $id) {
            self::assertNotContains($id, $manifest['consumes']['http']);
            self::assertArrayNotHasKey($id, $operations);
        }
    }

    public function test_unset_commerce_env_refuses_both_ports(): void
    {
        self::assertInstanceOf(CommerceCreditAccountResolver::class, $this->app->make(CreditAccountResolver::class));
        self::assertInstanceOf(CommerceCreditLedgerQuery::class, $this->app->make(CreditLedgerQuery::class));
        try {
            $this->app->make(CreditAccountResolver::class)->resolve(new CreditGateSubject(self::SCHOOL));
            self::fail('An unset Commerce endpoint must refuse the account selector.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school.commerce.credit_account_resolver.resolve', $error->operation);
            self::assertSame('commerce_wire_not_configured', $error->reason);
        }
        try {
            iterator_to_array($this->app->make(CreditLedgerQuery::class)->entriesFor(self::ACCOUNT));
            self::fail('An unset Commerce endpoint must refuse the ledger.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school.commerce.credit_ledger_query.entriesFor', $error->operation);
            self::assertSame('commerce_wire_not_configured', $error->reason);
        }
    }

    public function test_incomplete_commerce_env_stays_a_refusal(): void
    {
        foreach ([
            ['https://commerce.invalid', 'short'],
            ['', str_repeat('b', 40)],
            ['https://commerce.invalid', ''],
        ] as [$url, $secret]) {
            putenv($url === '' ? 'SCHOOL_COMMERCE_URL' : 'SCHOOL_COMMERCE_URL='.$url);
            putenv($secret === '' ? 'SCHOOL_COMMERCE_CREDENTIAL' : 'SCHOOL_COMMERCE_CREDENTIAL='.$secret);
            self::assertInstanceOf(CommerceCreditAccountResolver::class, $this->app->make(CreditAccountResolver::class));
            self::assertInstanceOf(CommerceCreditLedgerQuery::class, $this->app->make(CreditLedgerQuery::class));
        }
    }

    public function test_configured_commerce_env_binds_http_credit_ledger(): void
    {
        putenv('SCHOOL_COMMERCE_URL=https://commerce.invalid');
        putenv('SCHOOL_COMMERCE_CREDENTIAL='.str_repeat('b', 40));
        foreach (['testing', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            foreach (self::PORTS as $port) {
                self::assertInstanceOf(HttpCreditLedger::class, $this->app->make($port));
            }
        }
    }

    private function root(): string
    {
        for ($root = __DIR__; ! is_dir($root.'/contracts/_shared'); $root = dirname($root)) {
            if ($root === dirname($root)) {
                throw new LogicException('contracts not found');
            }
        }

        return $root;
    }
}
