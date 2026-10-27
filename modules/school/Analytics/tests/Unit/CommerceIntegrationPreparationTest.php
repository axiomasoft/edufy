<?php

declare(strict_types=1);

namespace Analytics\Tests\Unit;

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Application\Sources\BillingSource;
use Analytics\Infrastructure\Clients\Commerce\HttpCreditLedger;
use Analytics\Infrastructure\Clients\Commerce\HttpSchoolCreditActivity;
use Analytics\Infrastructure\Unavailable\CommerceCreditAccountResolver;
use Analytics\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Psr\Http\Message\RequestInterface;

/** Real provider and owner schemas; approval and HTTP replies exist only in this run's fixture. */
final class CommerceIntegrationPreparationTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const ACCOUNT = '01920000-0000-7000-8000-000000000011';

    private const PORTS = [CreditAccountResolver::class, CreditLedgerQuery::class];

    private string $basePath;

    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = $this->app->basePath();
        foreach (['SCHOOL_COMMERCE_URL' => 'https://legacy.invalid', 'SCHOOL_COMMERCE_CREDENTIAL' => str_repeat('l', 40),
            'EDUFY_WIRE_CONTRACTS' => $this->root().'/contracts'] as $name => $value) {
            $saved = getenv($name);
            putenv($name.'='.$value);
            $this->beforeApplicationDestroyed(static fn () => putenv($saved === false ? $name : $name.'='.$saved));
        }
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->basePath);
        parent::tearDown();
    }

    public function test_billing_defaults_off_and_preserves_legacy_and_unavailable_bindings(): void
    {
        self::assertFalse(config('analytics.billing.enabled'));
        self::assertFalse(ServiceCatalog::read('capabilities.json')['capabilities']['school.billing.consumer']['available']);
        $manifest = json_decode((string) file_get_contents($this->root().'/apps/school/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $contracts = json_decode((string) file_get_contents($this->root().'/contracts/commerce/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['commerce.credit_accounts.resolve', 'commerce.ledger.read',
            'commerce.credit_account_resolver.resolve', 'commerce.credit_ledger_query.entries_for'] as $id) {
            self::assertContains($id, $manifest['consumes']['http']);
            $operation = array_values(array_filter($contracts['operations'], fn (array $op): bool => $op['id'] === $id))[0];
            self::assertNotEmpty(array_filter($operation['ports'], fn (array $port): bool => $port['consumer_service'] === 'school'
                && $port['consumer_module'] === 'Analytics' && in_array($port['port'], self::PORTS, true)));
        }
        $this->configured();
        $this->app['config']->set('analytics.billing.enabled', false);
        foreach (['testing', 'production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            foreach (self::PORTS as $port) {
                self::assertInstanceOf(HttpSchoolCreditActivity::class, $this->app->make($port));
            }
        }
        putenv('SCHOOL_COMMERCE_URL');
        putenv('SCHOOL_COMMERCE_CREDENTIAL');
        self::assertInstanceOf(CommerceCreditAccountResolver::class, $this->app->make(CreditAccountResolver::class));
        self::assertInstanceOf(CommerceCreditLedgerQuery::class, $this->app->make(CreditLedgerQuery::class));
    }

    public function test_opt_in_requires_present_available_school_owned_catalog_approval(): void
    {
        $this->configured();
        $this->approval(entry: null);
        foreach (self::PORTS as $port) {
            $this->refuses(fn () => $this->app->make($port), 'not_in_service_catalog');
        }
        $this->approval(['available' => false, 'owner' => 'school', 'reason' => 'fixture_not_approved']);
        foreach (self::PORTS as $port) {
            $this->refuses(fn () => $this->app->make($port), 'fixture_not_approved');
        }
        $this->approval(['available' => true, 'owner' => 'commerce']);
        foreach (self::PORTS as $port) {
            $this->refuses(fn () => $this->app->make($port), 'billing_approval_owner_mismatch');
        }
    }

    public function test_incomplete_opt_in_refuses_both_ports_without_legacy_credential_fallback(): void
    {
        $this->approval();
        foreach (['url' => [null, '', 'invalid', 'ftp://billing.invalid'],
            'credential' => [null, 'invalid'], 'credential.secret' => [null, '', 'short', str_repeat(' ', 40)],
            'credential.caller' => [null, 'ai'], 'credential.owner' => [null, 'school'],
            'credential.operations' => [null, [], ['*'], ['commerce.ledger.read'],
                ['commerce.credit_accounts.resolve', 'commerce.ledger.read', 'commerce.reservations.reserve'],
                ['commerce.credit_accounts.resolve', 'commerce.ledger.read', 'commerce.ledger.read']],
            'enabled' => [null, 'true', 1]] as $field => $values) {
            foreach ($values as $value) {
                $this->configured();
                $this->app['config']->set('analytics.billing.'.$field, $value);
                foreach (self::PORTS as $port) {
                    $this->refuses(fn () => $this->app->make($port), 'billing_configuration_incomplete');
                }
            }
        }
    }

    public function test_production_and_staging_refuse_opt_in_even_with_full_config_and_approval(): void
    {
        $this->configured();
        $this->approval();
        foreach (['production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            foreach (self::PORTS as $port) {
                $this->refuses(fn () => $this->app->make($port), 'p410_acceptance_required');
            }
        }
    }

    public function test_approved_provider_uses_owner_operations_and_preserves_pagination_and_unknowns(): void
    {
        $this->configured();
        $this->approval();
        $this->app->instance('env', 'local');
        $this->wire(fn (array $body): mixed => isset($body['payload']['subject']) ? self::ACCOUNT
            : ($body['payload']['after_seq'] === 0 ? $this->page([$this->entry(1, '120.0000')], 1, 2)
                : $this->page([$this->entry(2, '-25.0000')], through: 2)));
        foreach (self::PORTS as $port) {
            self::assertInstanceOf(HttpCreditLedger::class, $this->app->make($port));
        }
        $date = new DateTimeImmutable('2026-10-16T00:00:00+04:00');
        $source = $this->app->make(BillingSource::class);
        self::assertSame('20.83', $this->school(fn () => $source->burnRatePercent(self::SCHOOL, $date)));
        self::assertCount(3, $this->requests);
        foreach ($this->requests as $i => $request) {
            self::assertSame('billing.invalid', $request->getUri()->getHost());
            self::assertSame('Bearer '.str_repeat('b', 40), $request->getHeaderLine('Authorization'));
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['type' => 'school', 'owner' => 'commerce', 'id' => self::SCHOOL,
                'purpose' => $i === 0 ? 'credit_accounts.resolve' : 'ledger.read'], $body['scope']);
            self::assertSame($i === 0 ? '/internal/v1/credit-accounts/resolve' : '/internal/v1/ledger/read', $request->getUri()->getPath());
            self::assertSame($i === 0 ? ['subject' => ['school_id' => self::SCHOOL, 'user_id' => null]] : [
                'account_id' => self::ACCOUNT, 'from' => '2026-10-16T00:00:00.000000+04:00', 'to' => '2026-10-16T23:59:59.000000+04:00',
                'after_seq' => $i === 1 ? 0 : 1, 'through_seq' => $i === 1 ? null : 2, 'limit' => 500, 'reference' => null,
            ], $body['payload']);
        }
        $this->wire(fn (): mixed => null);
        self::assertNull($this->school(fn () => $this->app->make(BillingSource::class)->burnRatePercent(self::SCHOOL, $date)));
        self::assertCount(4, $this->requests); // Missing account remains unknown, with no ledger read.
        $this->wire(fn (array $body): mixed => isset($body['payload']['subject']) ? self::ACCOUNT : $this->page());
        self::assertNull($this->school(fn () => $this->app->make(BillingSource::class)->burnRatePercent(self::SCHOOL, $date)));
        $this->wire(fn (): Response => new Response(503, [], '{}'));
        try {
            $this->school(fn () => $this->app->make(BillingSource::class)->burnRatePercent(self::SCHOOL, $date));
            self::fail('Unavailable owner must not become a zero percentage or legacy fallback.');
        } catch (CapabilityUnavailable) {
            self::assertCount(7, $this->requests); // No retry or legacy request.
        }
    }

    public function test_opt_in_provider_rejects_platform_cross_school_and_foreign_holder_before_exposure(): void
    {
        $this->configured();
        $this->approval();
        $this->wire(fn (): mixed => self::ACCOUNT);
        $tenant = $this->app->make(TenantContext::class);
        $accounts = $this->app->make(CreditAccountResolver::class);
        $ledger = $this->app->make(CreditLedgerQuery::class);
        foreach ([fn () => $accounts->resolve(new CreditGateSubject(self::SCHOOL)),
            fn () => iterator_to_array($ledger->entriesFor(self::ACCOUNT))] as $attempt) {
            try {
                $tenant->runFor(TenantKey::platform(), $attempt);
                self::fail('An explicit school is required.');
            } catch (CapabilityUnavailable) {
                self::assertSame([], $this->requests);
            }
        }
        try {
            $this->school(fn () => $accounts->resolve(new CreditGateSubject(self::ACCOUNT)));
            self::fail('A foreign school subject must fail before HTTP.');
        } catch (LogicException) {
            self::assertSame([], $this->requests);
        }
        $this->wire(fn (): array => array_replace($this->page([$this->entry(1, '120.0000')], through: 1), ['school_holder_id' => self::ACCOUNT]));
        try {
            $this->school(fn () => iterator_to_array($this->app->make(CreditLedgerQuery::class)->entriesFor(self::ACCOUNT)));
            self::fail('A foreign holder must fail before exposing entries.');
        } catch (CapabilityUnavailable) {
            self::assertCount(1, $this->requests);
        }
    }

    public function test_opt_in_provider_aborts_a_later_page_failure_without_partial_analytics(): void
    {
        $this->configured();
        $this->approval();
        $this->wire(fn (array $body): mixed => isset($body['payload']['subject']) ? self::ACCOUNT
            : ($body['payload']['after_seq'] === 0 ? $this->page([$this->entry(1, '120.0000')], 1, 2)
                : new Response(503, [], '{}')));
        try {
            $this->school(fn () => $this->app->make(BillingSource::class)->burnRatePercent(self::SCHOOL, new DateTimeImmutable('2026-10-16')));
            self::fail('A failed later page cannot produce partial analytics.');
        } catch (CapabilityUnavailable) {
            self::assertCount(3, $this->requests);
        }
    }

    public function test_opt_in_provider_keeps_the_chassis_transaction_guard_before_http(): void
    {
        $this->configured();
        $this->approval();
        $this->wire(fn (): mixed => self::ACCOUNT);
        $connection = \Mockery::mock(Connection::class);
        $connection->shouldReceive('transactionLevel')->andReturn(1);
        $connection->shouldReceive('disconnect');
        $database = \Mockery::mock(DatabaseManager::class);
        $database->shouldReceive('getConnections')->andReturn(['billing_transaction' => $connection]);
        $this->app->instance('db', $database);
        foreach ([fn () => $this->app->make(CreditAccountResolver::class)->resolve(new CreditGateSubject(self::SCHOOL)),
            fn () => iterator_to_array($this->app->make(CreditLedgerQuery::class)->entriesFor(self::ACCOUNT))] as $attempt) {
            try {
                $this->school($attempt);
                self::fail('An open local SQL transaction must prevent HTTP.');
            } catch (CapabilityUnavailable) {
                self::assertSame([], $this->requests);
            }
        }
    }

    private function configured(): void
    {
        $this->app['config']->set('analytics.billing', require dirname(__DIR__, 2).'/config/billing.php');
        $this->app['config']->set(['analytics.billing.enabled' => true, 'analytics.billing.url' => 'https://billing.invalid',
            'analytics.billing.credential.secret' => str_repeat('b', 40)]);
    }

    private function approval(?array $entry = ['available' => true, 'owner' => 'school']): void
    {
        $fixture = storage_path('analytics-billing-fixture');
        $directory = $fixture.'/bootstrap/catalog';
        if (! is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }
        file_put_contents($directory.'/capabilities.json', json_encode(['capabilities' => $entry === null ? [] : [
            'school.billing.consumer' => $entry,
        ]], JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
    }

    private function refuses(callable $attempt, string $reason): void
    {
        try {
            $attempt();
            self::fail('Billing opt-in must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school.billing.consumer', $error->operation);
            self::assertSame($reason, $error->reason);
        }
    }

    private function wire(callable $answer): void
    {
        $this->app->forgetInstance(BillingSource::class);
        $this->app->bind(WireClient::class, function ($app, array $parameters) use ($answer): WireClient {
            self::assertSame('school', $parameters['endpoint']->caller);
            self::assertSame('commerce', $parameters['endpoint']->owner);
            $http = new Client(['handler' => function (RequestInterface $request) use ($answer): FulfilledPromise {
                $this->requests[] = $request;
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $result = $answer($body);

                return new FulfilledPromise($result instanceof Response ? $result : new Response(200, [], json_encode([
                    'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
                ], JSON_THROW_ON_ERROR)));
            }]);

            return new WireClient($parameters['catalog'], $parameters['endpoint'], http: $http);
        });
    }

    private function school(callable $attempt): mixed
    {
        return $this->app->make(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), $attempt);
    }

    private function page(array $entries = [], ?int $next = null, int $through = 0): array
    {
        return ['entries' => $entries, 'through_seq' => $through, 'next_after_seq' => $next, 'consume_entry_id' => null, 'school_holder_id' => self::SCHOOL];
    }

    private function entry(int $seq, string $delta): array
    {
        return ['id' => '01920000-0000-7000-8000-00000000010'.$seq, 'account_id' => self::ACCOUNT, 'prev_entry_id' => null,
            'seq' => $seq, 'delta' => $delta, 'balance_after' => '95.0000', 'entry_type' => $seq === 1 ? 'plan_grant' : 'consume',
            'created_at' => '2026-10-16T12:00:00.123456+04:00', 'reference_type' => null, 'reference_id' => null];
    }

    private function root(): string
    {
        return dirname(__DIR__, 5);
    }
}
