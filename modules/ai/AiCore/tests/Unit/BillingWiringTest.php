<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Infrastructure\Clients\Commerce\HttpAgentEntitlements;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use AiCore\Infrastructure\Clients\Commerce\HttpCreditActivity;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/** Real provider and wire mapping; approval and transport exist only in this run's fixture. */
final class BillingWiringTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const OPERATION = '01920000-0000-7000-8000-000000000002';

    private const RESERVATION = '01920000-0000-7000-8000-000000000003';

    private const PORTS = [CommerceReservations::class, CreditLedgerQuery::class, EntitlementPort::class];

    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = $this->app->basePath();
        $this->app['config']->set('aicore.billing', require dirname(__DIR__, 2).'/config/billing.php');
        foreach (['AI_COMMERCE_URL' => 'https://legacy.invalid', 'AI_COMMERCE_CREDENTIAL' => str_repeat('l', 40)] as $name => $value) {
            $saved = getenv($name);
            putenv($name.'='.$value);
            $this->beforeApplicationDestroyed(static fn () => putenv($saved === false ? $name : $name.'='.$saved));
        }
        // Preserve the old endpoint while proving it is never a fallback for an incomplete opt-in.
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->basePath);
        parent::tearDown();
    }

    public function test_billing_flag_defaults_off_and_preserves_all_legacy_bindings(): void
    {
        self::assertFalse(config('aicore.billing.enabled'));
        $this->configured();
        $this->app['config']->set('aicore.billing.enabled', false);
        foreach (['testing', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            foreach ([CommerceReservations::class => HttpCommerceReservations::class,
                CreditLedgerQuery::class => HttpCreditActivity::class, EntitlementPort::class => HttpAgentEntitlements::class] as $port => $legacy) {
                self::assertInstanceOf($legacy, $this->app->make($port));
            }
        }
    }

    public function test_opt_in_requires_present_available_approval_owned_by_ai(): void
    {
        $this->configured();
        $this->refuses(fn () => $this->app->make(CommerceReservations::class), 'not_in_service_catalog');
        $this->approval(false);
        $this->refuses(fn () => $this->app->make(CommerceReservations::class), 'fixture_not_approved');
        $this->approval(owner: 'content');
        $this->refuses(fn () => $this->app->make(CommerceReservations::class), 'billing_approval_owner_mismatch');
    }

    public function test_incomplete_or_foreign_credentials_refuse_every_opt_in_port_without_legacy_fallback(): void
    {
        $this->approval();
        foreach (['url' => [null, '', 'invalid'], 'credential.secret' => [null, '', str_repeat(' ', 40), 'short'],
            'credential.caller' => ['content'], 'credential.owner' => ['school'],
            'credential.operations' => [[], ['*']], 'enabled' => ['true', null]] as $field => $values) {
            foreach ($values as $value) {
                $this->configured();
                $this->app['config']->set('aicore.billing.'.$field, $value);
                foreach (self::PORTS as $port) {
                    $this->refuses(fn () => $this->app->make($port), 'billing_configuration_incomplete');
                }
            }
        }
        $this->configured();
        $operations = config('aicore.billing.credential.operations');
        array_pop($operations);
        $this->app['config']->set('aicore.billing.credential.operations', $operations);
        $this->refuses(fn () => $this->app->make(CommerceReservations::class), 'billing_configuration_incomplete');
    }

    public function test_approved_local_wiring_uses_billing_and_preserves_exact_amount_and_retry_identity(): void
    {
        $savedContracts = getenv('EDUFY_WIRE_CONTRACTS');
        putenv('EDUFY_WIRE_CONTRACTS='.dirname(__DIR__, 5).'/contracts');
        $this->beforeApplicationDestroyed(static fn () => putenv($savedContracts === false
            ? 'EDUFY_WIRE_CONTRACTS' : 'EDUFY_WIRE_CONTRACTS='.$savedContracts));
        $this->configured();
        $this->approval();
        $this->app->instance('env', 'local');
        $history = [];
        $http = new MockHandler([
            new RequestException('lost reply', new Request('POST', '/internal/v1/reservations/reserve')),
            new Response(200, [], json_encode(['operation_id' => self::OPERATION, 'status' => 'done', 'revision' => null,
                'data' => ['result' => ['reservation_id' => self::RESERVATION, 'lease_expires_at' => '2026-10-28T12:00:00Z']]], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($http);
        $stack->push(Middleware::history($history));
        $this->app->bind(WireClient::class, fn ($app, array $parameters) => new WireClient(
            $parameters['catalog'], $parameters['endpoint'], http: new Client(['handler' => $stack])));
        foreach (self::PORTS as $port) {
            self::assertInstanceOf(HttpBillingClient::class, $this->app->make($port));
        }
        $client = $this->app->make(CommerceReservations::class);
        $reserve = fn () => $client->reserve(self::OPERATION, 'school:'.self::SCHOOL, 9007199254740993, 'ai.run:lesson_summary', 900);
        $tenant = $this->app->make(TenantContext::class);
        $tenant->runFor(new TenantKey('school', self::SCHOOL), function () use ($reserve): void {
            self::assertSame('unknown', $reserve()->outcome);
            self::assertSame(self::RESERVATION, $reserve()->reservationId);
        });
        self::assertCount(2, $history);
        $first = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $second = json_decode((string) $history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::OPERATION, $first['operation_id']);
        self::assertSame($first['operation_id'], $second['operation_id']);
        self::assertSame($first['payload'], $second['payload']);
        self::assertSame(['minor_units' => 9007199254740993, 'unit' => 'XCR'], $first['payload']['amount']);
        foreach ($history as $call) {
            self::assertSame('billing.invalid', $call['request']->getUri()->getHost());
            self::assertSame('/internal/v1/reservations/reserve', $call['request']->getUri()->getPath());
            self::assertSame('Bearer '.str_repeat('a', 40), $call['request']->getHeaderLine('Authorization'));
        }
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/apps/ai/service.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (config('aicore.billing.credential.operations') as $operation) {
            self::assertContains($operation, $manifest['consumes']['http']);
        }
    }

    public function test_production_and_staging_cannot_activate_billing_even_with_full_config_and_approval(): void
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

    private function configured(): void
    {
        $this->app['config']->set('aicore.billing', require dirname(__DIR__, 2).'/config/billing.php');
        $this->app['config']->set(['aicore.billing.enabled' => true, 'aicore.billing.url' => 'https://billing.invalid',
            'aicore.billing.credential.secret' => str_repeat('a', 40)]);
    }

    private function approval(bool $available = true, string $owner = 'ai'): void
    {
        $fixture = storage_path('billing-fixture');
        $directory = $fixture.'/bootstrap/catalog';
        if (! is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }
        file_put_contents($directory.'/capabilities.json', json_encode(['capabilities' => [
            'ai.billing.consumer' => ['available' => $available, 'owner' => $owner, 'reason' => 'fixture_not_approved'],
        ]], JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
    }

    private function refuses(callable $attempt, string $reason): void
    {
        try {
            $attempt();
            self::fail('Billing opt-in must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('ai.billing.consumer', $error->operation);
            self::assertSame($reason, $error->reason);
        }
    }
}
