<?php

declare(strict_types=1);

namespace Billing\Tests\Feature\Reservations;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\GateDecision;
use ContentStudio\Infrastructure\Clients\Commerce\HttpCreditReservations;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\PolicySnapshotFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

/** Prepared ContentStudio source through real Billing HTTP and commits; no consumer provider or runtime binding. */
final class PreparedContentReservationWireTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const BEARER = 'prepared-content-reservation-wire-test-only';

    private array $requests = [];

    private array $responses = [];

    private CreditAccount $account;

    private string $school;

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(base_path(), 2);
        // Load only the prepared consumer's port types and adapter, never foreign ORM, app or providers.
        foreach (['CreditGateSubject', 'CreditReservationRelease', 'GateDecision', 'CreditReservations'] as $type) {
            require_once $root.'/modules/content/ContentStudio/src/Application/Ports/Commerce/'.$type.'.php';
        }
        require_once $root.'/modules/content/ContentStudio/src/Infrastructure/Clients/Commerce/HttpCreditReservations.php';
        BillingPolicy::forPlatform();
        config(['commerce.wire.credentials' => [[
            'caller' => 'content', 'sha256' => hash('sha256', self::BEARER), 'testing' => true,
            'operations' => ['commerce.reservations.reserve'],
        ]]]);
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $this->school = (string) Str::uuid7();
        $this->account = $this->account($this->school, '1.2501');
    }

    public function test_prepared_content_price_reservation_recovers_a_lost_committed_reply_without_duplicate_or_overspend(): void
    {
        $context = $this->context($this->school);
        $consumer = $this->consumer($context, loseFirstReply: true);
        $this->unavailable(fn () => $this->reserve($consumer), 'wire:timeout:unknown');
        $this->assertCount(1, $this->requests, 'Unknown must not cause an automatic retry or release.');
        $this->assertSame(200, $this->responses[0]['status']);
        $this->assertSame(0, DB::transactionLevel(), 'Reply loss follows an actual owner commit.');
        $held = Reservation::query()->sole();
        $this->assertSame($context->operationId, $held->operation_id);
        $this->assertSame('content', $held->caller);
        $this->assertSame($this->account->id, $held->account_ref);
        $this->assertSame(12501, $held->amount_minor);
        $this->assertSame('XCR', $held->currency);
        $this->assertSame('content_video_gen', $held->purpose);
        $this->assertSame('reserved', $held->state);
        $this->assertSame(1, DB::table('bil_wire_commands')->where('caller_service', 'content')
            ->where('operation_id', $context->operationId)->count());

        $retryContext = $this->context($this->school, $context->operationId, $context->causationId);
        $retry = $this->reserve($this->consumer($retryContext));
        $this->assertTrue($retry->isReserved());
        $this->assertNull($retry->accountId, 'The reservation handle must not be exposed as a credit account.');
        $this->assertSame($held->id, $retry->reservationId);
        $this->assertSame($this->responses[0]['body']['data']['result']['lease_expires_at'], $retry->leaseExpiresAt);
        $this->assertSame('true', $this->responses[1]['replay']);
        $this->assertSame($this->requests[0]['payload'], $this->requests[1]['payload']);
        $this->assertSame($context->operationId, $this->requests[1]['operation_id']);
        $this->assertNotSame($context->correlationId, $this->requests[1]['correlation_id']);
        $this->assertSame($context->causationId, $this->requests[0]['causation_id']);
        $this->assertSame($context->actorCredential, $this->requests[0]['actor_credential']);
        $this->assertSame($context->reason, $this->requests[0]['reason']);
        $this->assertSame(['type' => 'platform', 'owner' => 'commerce', 'id' => null,
            'purpose' => 'reservations.reserve'], $this->requests[0]['scope']);
        $this->assertSame(['account_ref' => 'school:'.$this->school,
            'amount' => ['minor_units' => 12501, 'unit' => 'credit'],
            'purpose' => 'content_video_gen', 'lease_seconds' => 300], $this->requests[0]['payload']);

        $this->unavailable(fn () => $this->reserve($consumer, '1.2500'), 'wire:idempotency_conflict:not_applied');
        $this->assertSame(409, $this->responses[2]['status']);
        $this->assertSame('idempotency_conflict', $this->responses[2]['body']['code']);
        $competing = $this->reserve($this->consumer($this->context($this->school)), '0.0001');
        $this->assertTrue($competing->isDenied());
        $this->assertSame('insufficient_credits', $competing->reason);
        $this->assertSame(409, $this->responses[3]['status']);
        $this->assertCount(4, $this->requests);
        $this->assertSame($held->id, Reservation::query()->sole()->id);
        $this->assertSame(12501, Reservation::query()->sole()->amount_minor);
        $this->assertSame('reserved', Reservation::query()->sole()->state);
        $this->assertSame('1.2501', $this->account->refresh()->balance);
        $this->assertSame(0, CreditEntry::query()->count());
    }

    public function test_prepared_content_price_conversion_is_exact_for_one_unit_schema_limit_and_large_owner_denial(): void
    {
        foreach (['0.0001' => 1, '9999999999.9999' => 99999999999999] as $price => $minor) {
            $school = (string) Str::uuid7();
            $account = $this->account($school, $price);
            $context = $this->context($school);
            $decision = $this->reserve($this->consumer($context), $price, $school);
            $this->assertTrue($decision->isReserved());
            $held = Reservation::query()->where('operation_id', $context->operationId)->sole();
            $this->assertSame($account->id, $held->account_ref);
            $this->assertSame($minor, $held->amount_minor);
            $this->assertSame($minor, $this->requests[array_key_last($this->requests)]['payload']['amount']['minor_units']);
            $this->assertSame($price, $account->refresh()->balance);
        }
        // Beyond float's integer precision, the request must still reach the owner exactly, then be denied.
        $large = $this->reserve($this->consumer($this->context($this->school)), '900719925474.0993');
        $this->assertTrue($large->isDenied());
        $this->assertSame('insufficient_credits', $large->reason);
        $this->assertSame(9007199254740993, $this->requests[2]['payload']['amount']['minor_units']);
        $this->assertSame(409, $this->responses[2]['status']);
        $this->assertSame('1.2501', $this->account->refresh()->balance);
        $this->assertSame(2, Reservation::query()->count());
        $this->assertSame(0, CreditEntry::query()->count());
    }

    public function test_prepared_content_school_checks_and_owner_replay_cannot_cross_or_pool_school_accounts(): void
    {
        $otherSchool = (string) Str::uuid7();
        $otherAccount = $this->account($otherSchool, '1.2501');
        $context = $this->context($this->school);
        $consumer = $this->consumer($context);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($consumer, $otherSchool, $context): void {
            foreach ([new CreditGateSubject(schoolId: $otherSchool),
                new CreditGateSubject(schoolId: $this->school, userId: (string) Str::uuid7())] as $subject) {
                $this->unavailable(fn () => $consumer->reserve($subject, 'content_video_gen', '1.2501'), 'wire:forbidden:not_applied');
            }
            $wrongScope = $this->consumer($this->context($otherSchool));
            $this->unavailable(fn () => $wrongScope->reserve(new CreditGateSubject(schoolId: $this->school), 'content_video_gen', '1.2501'), 'wire:forbidden:not_applied');
            $noActor = $this->consumer(new CallContext($context->operationId, $context->correlationId, $context->scope));
            $this->unavailable(fn () => $noActor->reserve(new CreditGateSubject(schoolId: $this->school), 'content_video_gen', '1.2501'), 'wire:forbidden:not_applied');
        });
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => $this->unavailable(
            fn () => $consumer->reserve(new CreditGateSubject(schoolId: $this->school), 'content_video_gen', '1.2501'), 'wire:forbidden:not_applied'));
        $this->assertSame([], $this->requests, 'Invalid school/subject/context must fail before owner IO.');
        $this->assertSame(0, Reservation::query()->count());

        $first = $this->reserve($consumer);
        $this->assertTrue($first->isReserved());
        $crossSchool = $this->consumer($this->context($otherSchool, $context->operationId));
        $this->unavailable(fn () => $this->reserve($crossSchool, school: $otherSchool), 'wire:idempotency_conflict:not_applied');
        $this->assertSame(409, $this->responses[1]['status']);
        $this->assertArrayNotHasKey('data', $this->responses[1]['body']);
        $this->assertSame('', $this->responses[1]['replay']);
        $denied = $this->reserve($this->consumer($this->context($this->school)), '0.0001');
        $this->assertSame('insufficient_credits', $denied->reason, 'A funded second school must not cover the first school hold.');
        $other = $this->reserve($this->consumer($this->context($otherSchool)), school: $otherSchool);
        $this->assertTrue($other->isReserved());
        $this->assertNotSame($first->reservationId, $other->reservationId);
        $this->assertSame($this->account->id, Reservation::query()->findOrFail($first->reservationId)->account_ref);
        $this->assertSame($otherAccount->id, Reservation::query()->findOrFail($other->reservationId)->account_ref);
        $this->assertSame(2, Reservation::query()->count());
        $this->assertSame('1.2501', $this->account->refresh()->balance);
        $this->assertSame('1.2501', $otherAccount->refresh()->balance);
        $this->assertSame(0, CreditEntry::query()->count());
    }

    public function test_prepared_content_real_owner_refusals_and_unauthorized_replay_fail_closed(): void
    {
        $absent = (string) Str::uuid7();
        $noAccount = $this->reserve($this->consumer($this->context($absent)), school: $absent);
        $this->assertTrue($noAccount->isDenied());
        $this->assertSame('no_account', $noAccount->reason);
        $this->assertNull($noAccount->reservationId);
        $this->assertSame(404, $this->responses[0]['status']);
        $insufficient = $this->reserve($this->consumer($this->context($this->school)), '1.2502');
        $this->assertTrue($insufficient->isDenied());
        $this->assertSame('insufficient_credits', $insufficient->reason);
        $this->assertNull($insufficient->reservationId);
        $this->assertSame(409, $this->responses[1]['status']);
        $ambiguous = (string) Str::uuid7();
        $this->account($ambiguous, '1.2501');
        $this->account($ambiguous, '1.2501', CreditAccount::SCHOOL_HOLDER_TYPES[1]);
        $this->unavailable(fn () => $this->reserve($this->consumer($this->context($ambiguous)), school: $ambiguous), 'wire:conflict:not_applied');
        $this->assertSame('commerce.account_ambiguous', $this->responses[2]['body']['details'][0]['reason']);
        $this->assertSame(0, Reservation::query()->count());

        $context = $this->context($this->school);
        $reserved = $this->reserve($this->consumer($context));
        $this->assertTrue($reserved->isReserved());
        $this->unavailable(fn () => $this->reserve($this->consumer($context, bearer: 'invalid-prepared-content-test-credential')), 'wire:unauthenticated:not_applied');
        $this->assertSame(401, $this->responses[4]['status']);
        $this->assertSame('', $this->responses[4]['replay']);
        $this->assertArrayNotHasKey('data', $this->responses[4]['body']);
        $this->assertSame(1, DB::table('bil_wire_commands')->where('operation_id', $context->operationId)->count());

        PolicySnapshotFixture::platform(array_replace(BillingPolicy::DEFAULTS, ['billing.overdue_policy' => 'block_new_ai']));
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => Invoice::factory()->create([
            'customer_type' => 'org_schools', 'customer_id' => $this->school, 'status' => InvoiceStatus::Overdue,
        ]));
        $overdue = $this->reserve($this->consumer($this->context($this->school)), '0.0001');
        $this->assertTrue($overdue->isDenied());
        $this->assertSame('overdue_invoice', $overdue->reason);
        $this->assertNull($overdue->reservationId);
        $this->assertSame(409, $this->responses[5]['status']);
        $this->assertCount(6, $this->requests);
        $this->assertSame($reserved->reservationId, Reservation::query()->sole()->id);
        $this->assertSame('reserved', Reservation::query()->sole()->state);
        $this->assertSame('1.2501', $this->account->refresh()->balance);
        $this->assertSame(0, CreditEntry::query()->count());
    }

    private function account(string $school, string $balance, string $holderType = 'org_schools'): CreditAccount
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create([
            'holder_type' => $holderType, 'holder_id' => $school, 'balance' => $balance,
        ]));
    }

    private function context(string $school, ?string $operation = null, ?string $causation = null): CallContext
    {
        return new CallContext($operation ?? CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'commerce', 'id' => $school, 'purpose' => 'reservations.reserve'],
            'opaque-content-test-actor', $causation ?? CallContext::uuid(), reason: 'content production');
    }

    private function reserve(HttpCreditReservations $consumer, string $price = '1.2501', ?string $school = null): GateDecision
    {
        $school ??= $this->school;

        return app(TenantContext::class)->runFor(new TenantKey('school', $school),
            fn (): GateDecision => $consumer->reserve(new CreditGateSubject(schoolId: $school), 'content_video_gen', $price));
    }

    private function unavailable(callable $attempt, string $reason): void
    {
        try {
            $attempt();
            $this->fail('Unknown or unauthorized owner answers must not authorize content generation.');
        } catch (CapabilityUnavailable $error) {
            $this->assertSame('commerce.reservations.reserve', $error->operation);
            $this->assertSame('commerce', $error->owner);
            $this->assertSame($reason, $error->reason);
        }
    }

    private function consumer(CallContext $context, bool $loseFirstReply = false, string $bearer = self::BEARER): HttpCreditReservations
    {
        $root = dirname(base_path(), 2);
        $http = new Client(['handler' => function (RequestInterface $request) use (&$loseFirstReply): PromiseInterface {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame('/internal/v1/reservations/reserve', $request->getUri()->getPath());
            $this->requests[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $response = $this->call($request->getMethod(), $request->getUri()->getPath(), server: [
                'HTTP_AUTHORIZATION' => $request->getHeaderLine('Authorization'),
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], content: (string) $request->getBody());
            $this->responses[] = ['status' => $response->getStatusCode(), 'body' => $response->json(),
                'replay' => (string) $response->headers->get('Edufy-Idempotent-Replay', '')];
            $this->assertSame(0, DB::transactionLevel());
            if ($loseFirstReply) {
                $loseFirstReply = false;
                $response->assertOk();
                throw new RequestException('Test-only reply loss after the real owner committed.', $request);
            }

            return Create::promiseFor(new Response($response->getStatusCode(), [
                'Content-Type' => 'application/json',
                'Edufy-Idempotent-Replay' => $response->headers->get('Edufy-Idempotent-Replay', ''),
            ], $response->getContent()));
        }]);

        return new HttpCreditReservations(new WireClient(new ContractCatalog($root.'/contracts'),
            new OwnerEndpoint('content', 'commerce', 'http://commerce.invalid', $bearer, testing: true), http: $http),
            app(TenantContext::class), $context);
    }
}
