<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit;

use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Infrastructure\Clients\Commerce\HttpCreditReservations;
use ContentStudio\Infrastructure\Unavailable\CommerceCreditReservations;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;

/** Real provider and wire mapping; approval and transport exist only in this run's fixture. */
final class BillingWiringTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const RESERVATION = '01920000-0000-7000-8000-000000000003';

    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = $this->app->basePath();
        $this->app['config']->set('contentstudio.billing', require dirname(__DIR__, 2).'/config/billing.php');
        DB::partialMock()->shouldReceive('transactionLevel')->andReturn(0)->byDefault();
        foreach (['CONTENT_COMMERCE_URL' => 'https://legacy.invalid', 'CONTENT_COMMERCE_CREDENTIAL' => str_repeat('l', 40)] as $name => $value) {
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

    public function test_billing_flag_defaults_off_and_preserves_the_unavailable_legacy_binding(): void
    {
        self::assertFalse(config('contentstudio.billing.enabled'));
        $this->configured();
        $this->app['config']->set('contentstudio.billing.enabled', false);
        foreach (['testing', 'production'] as $environment) {
            $this->app->instance('env', $environment);
            self::assertInstanceOf(CommerceCreditReservations::class, $this->app->make(CreditReservations::class));
            self::assertInstanceOf(CommerceCreditReservations::class,
                $this->app->makeWith(CreditReservations::class, ['context' => $this->context()]));
        }
    }

    public function test_opt_in_requires_present_available_approval_owned_by_content(): void
    {
        $this->configured();
        $this->refuses(fn () => $this->resolve(), 'not_in_service_catalog');
        $this->approval(false);
        $this->refuses(fn () => $this->resolve(), 'fixture_not_approved');
        $this->approval(owner: 'ai');
        $this->refuses(fn () => $this->resolve(), 'billing_approval_owner_mismatch');
    }

    public function test_incomplete_or_foreign_credentials_refuse_opt_in_without_using_legacy_credentials(): void
    {
        $this->approval();
        foreach (['url' => [null, '', 'invalid'], 'credential.secret' => [null, '', str_repeat(' ', 40), 'short'],
            'credential.caller' => ['ai'], 'credential.owner' => ['school'],
            'credential.operations' => [[], ['*'], ['commerce.reservations.reserve', 'commerce.reservations.capture']],
            'enabled' => ['true', null]] as $field => $values) {
            foreach ($values as $value) {
                $this->configured();
                $this->app['config']->set('contentstudio.billing.'.$field, $value);
                $this->refuses(fn () => $this->resolve(), 'billing_configuration_incomplete');
            }
        }
    }

    public function test_opt_in_never_invents_the_callers_persisted_context(): void
    {
        $this->configured();
        $this->approval();
        foreach ([null, 'invalid'] as $context) {
            try {
                $this->app->makeWith(CreditReservations::class, ['context' => $context]);
                self::fail('A durable caller context is mandatory.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('commerce.reservations.reserve', $error->operation);
                self::assertSame('persisted_context_required', $error->reason);
            }
        }
    }

    public function test_approved_local_wiring_preserves_exact_decimal_price_and_the_entire_retry_context(): void
    {
        $savedContracts = getenv('EDUFY_WIRE_CONTRACTS');
        putenv('EDUFY_WIRE_CONTRACTS='.dirname(__DIR__, 5).'/contracts');
        $this->beforeApplicationDestroyed(static fn () => putenv($savedContracts === false
            ? 'EDUFY_WIRE_CONTRACTS' : 'EDUFY_WIRE_CONTRACTS='.$savedContracts));
        $this->configured();
        $this->approval();
        $this->app->instance('env', 'local');
        $context = $this->context();
        $history = [];
        $http = new MockHandler([
            new RequestException('lost reply', new Request('POST', '/internal/v1/reservations/reserve')),
            new Response(200, [], json_encode(['operation_id' => $context->operationId, 'status' => 'done', 'revision' => null,
                'data' => ['result' => ['reservation_id' => self::RESERVATION, 'lease_expires_at' => '2026-10-28T12:00:00Z']]], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($http);
        $stack->push(Middleware::history($history));
        $this->app->bind(WireClient::class, fn ($app, array $parameters) => new WireClient(
            $parameters['catalog'], $parameters['endpoint'], http: new Client(['handler' => $stack])));
        $client = $this->app->makeWith(CreditReservations::class, ['context' => $context]);
        self::assertInstanceOf(HttpCreditReservations::class, $client);
        $reserve = fn () => $client->reserve(new CreditGateSubject(schoolId: self::SCHOOL), 'content_video_gen', '900719925474.0993');
        $this->app->make(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), function () use ($reserve): void {
            try {
                $reserve();
                self::fail('A lost reply must remain unknown.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('wire:timeout:unknown', $error->reason);
            }
            self::assertSame(self::RESERVATION, $reserve()->reservationId);
        });
        self::assertCount(2, $history);
        $first = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($first, json_decode((string) $history[1]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($context->operationId, $first['operation_id']);
        self::assertSame($context->correlationId, $first['correlation_id']);
        self::assertSame($context->causationId, $first['causation_id']);
        self::assertSame($context->actorCredential, $first['actor_credential']);
        self::assertSame($context->reason, $first['reason']);
        self::assertSame($context->expectedRevision, $first['expected_revision']);
        self::assertSame(['minor_units' => 9007199254740993, 'unit' => 'credit'], $first['payload']['amount']);
        foreach ($history as $call) {
            self::assertSame('billing.invalid', $call['request']->getUri()->getHost());
            self::assertSame('/internal/v1/reservations/reserve', $call['request']->getUri()->getPath());
            self::assertSame('Bearer '.str_repeat('c', 40), $call['request']->getHeaderLine('Authorization'));
        }
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/apps/content/service.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('commerce.reservations.reserve', $manifest['consumes']['http']);
    }

    public function test_production_and_staging_cannot_activate_billing_even_with_context_config_and_approval(): void
    {
        $this->configured();
        $this->approval();
        foreach (['production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            $this->refuses(fn () => $this->resolve(), 'p410_acceptance_required');
        }
    }

    private function resolve(): CreditReservations
    {
        return $this->app->makeWith(CreditReservations::class, ['context' => $this->context()]);
    }

    private function context(): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'commerce', 'id' => self::SCHOOL, 'purpose' => 'reservations.reserve',
        ], 'persisted-actor-credential', CallContext::uuid(), reason: 'content production');
    }

    private function configured(): void
    {
        $this->app['config']->set('contentstudio.billing', require dirname(__DIR__, 2).'/config/billing.php');
        $this->app['config']->set(['contentstudio.billing.enabled' => true, 'contentstudio.billing.url' => 'https://billing.invalid',
            'contentstudio.billing.credential.secret' => str_repeat('c', 40)]);
    }

    private function approval(bool $available = true, string $owner = 'content'): void
    {
        $fixture = storage_path('billing-fixture');
        $directory = $fixture.'/bootstrap/catalog';
        if (! is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }
        file_put_contents($directory.'/capabilities.json', json_encode(['capabilities' => [
            'content.billing.consumer' => ['available' => $available, 'owner' => $owner, 'reason' => 'fixture_not_approved'],
        ]], JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
    }

    private function refuses(callable $attempt, string $reason): void
    {
        try {
            $attempt();
            self::fail('Billing opt-in must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('content.billing.consumer', $error->operation);
            self::assertSame($reason, $error->reason);
        }
    }
}
