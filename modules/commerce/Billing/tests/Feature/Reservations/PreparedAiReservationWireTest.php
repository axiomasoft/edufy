<?php

declare(strict_types=1);

namespace Billing\Tests\Feature\Reservations;

use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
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

/** Prepared consumer source through the real owner HTTP kernel; no consumer provider or runtime binding. */
final class PreparedAiReservationWireTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const BEARER = 'prepared-ai-reservation-wire-test-only';

    private array $requests = [];

    private array $responses = [];

    private CreditAccount $account;

    private string $school;

    protected function setUp(): void
    {
        parent::setUp();
        BillingPolicy::forPlatform();
        config(['commerce.wire.credentials' => [[
            'caller' => 'ai', 'sha256' => hash('sha256', self::BEARER), 'testing' => true,
            'operations' => ['commerce.reservations.reserve'],
        ]]]);
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $this->school = (string) Str::uuid7();
        $this->account = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): CreditAccount => CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $this->school, 'balance' => '10.0000']));
    }

    public function test_prepared_ai_reserve_recovers_a_lost_committed_owner_reply_with_the_same_operation(): void
    {
        $consumer = $this->consumer(loseFirstReply: true);
        $operation = (string) Str::uuid7();
        $unknown = $consumer->reserve($operation, 'school:'.$this->school, 100000, 'ai.run:lesson_summary', 900);

        $this->assertSame('unknown', $unknown->outcome);
        $this->assertSame('wire:timeout:unknown', $unknown->reason);
        $this->assertNull($unknown->reservationId);
        $this->assertCount(1, $this->requests, 'Transport uncertainty must not trigger an automatic retry.');
        $this->assertSame(200, $this->responses[0]['status']);
        $this->assertSame(0, DB::transactionLevel(), 'The lost response follows an actual owner commit.');
        $held = Reservation::query()->sole();
        $this->assertSame($operation, $held->operation_id);
        $this->assertSame('ai', $held->caller);
        $this->assertSame($this->account->id, $held->account_ref);
        $this->assertSame(100000, $held->amount_minor);
        $this->assertSame('reserved', $held->state);
        $this->assertSame(1, DB::table('bil_wire_commands')->where('operation_id', $operation)->count());

        $retry = $consumer->reserve($operation, 'school:'.$this->school, 100000, 'ai.run:lesson_summary', 900);
        $this->assertSame('reserved', $retry->outcome);
        $this->assertSame($held->id, $retry->reservationId);
        $this->assertSame($this->responses[0]['body']['data']['result']['lease_expires_at'], $retry->leaseExpiresAt);
        $this->assertSame('true', $this->responses[1]['replay']);
        $this->assertSame($this->requests[0]['payload'], $this->requests[1]['payload']);
        $this->assertSame($operation, $this->requests[1]['operation_id']);
        $this->assertNotSame($this->requests[0]['correlation_id'], $this->requests[1]['correlation_id']);
        $this->assertSame(['type' => 'platform', 'owner' => 'commerce', 'id' => null,
            'purpose' => 'reservations.reserve'], $this->requests[0]['scope']);
        $this->assertNull($this->requests[0]['actor_credential']);

        $changed = $consumer->reserve($operation, 'school:'.$this->school, 90000, 'ai.run:lesson_summary', 900);
        $this->assertSame('rejected', $changed->outcome);
        $this->assertSame(409, $this->responses[2]['status']);
        $this->assertSame('idempotency_conflict', $this->responses[2]['body']['code']);
        $competing = $consumer->reserve((string) Str::uuid7(), 'school:'.$this->school, 1, 'ai.run:lesson_summary', 900);
        $this->assertSame('rejected', $competing->outcome, 'The full-balance hold must still prevent overspend.');
        $this->assertSame(409, $this->responses[3]['status']);
        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(100000, Reservation::query()->sole()->amount_minor);
        $this->assertSame('10.0000', $this->account->refresh()->balance);
        $this->assertSame(0, CreditEntry::query()->count());
    }

    public function test_prepared_ai_reserve_credential_cannot_capture_or_replay_without_authentication(): void
    {
        $consumer = $this->consumer();
        $operation = (string) Str::uuid7();
        $reserved = $consumer->reserve($operation, 'school:'.$this->school, 100000, 'ai.run:lesson_summary', 900);
        $this->assertSame('reserved', $reserved->outcome);

        $capture = $consumer->capture((string) Str::uuid7(), $reserved->reservationId, 100000);
        $this->assertSame('rejected', $capture->outcome);
        $this->assertSame(403, $this->responses[1]['status']);
        $this->assertSame('forbidden', $this->responses[1]['body']['code']);
        $unauthorized = $this->consumer(bearer: 'invalid-prepared-ai-test-credential')
            ->reserve($operation, 'school:'.$this->school, 100000, 'ai.run:lesson_summary', 900);
        $this->assertSame('rejected', $unauthorized->outcome);
        $this->assertSame(401, $this->responses[2]['status']);
        $this->assertSame('', $this->responses[2]['replay']);
        $this->assertSame(1, DB::table('bil_wire_commands')->count());
        $this->assertSame('reserved', Reservation::query()->sole()->state);
        $this->assertSame('10.0000', $this->account->refresh()->balance);
        $this->assertSame(0, CreditEntry::query()->count());
    }

    private function consumer(bool $loseFirstReply = false, string $bearer = self::BEARER): HttpCommerceReservations
    {
        $root = dirname(base_path(), 2);
        // Follow the existing in-process owner fixture: load prepared consumer types only, never its app or ORM.
        foreach (['CreditGate', 'CreditLedger', 'CreditReservations', 'CommerceReservations', 'ReservationAnswer'] as $type) {
            require_once $root.'/modules/ai/AiCore/src/Application/Ports/Commerce/'.$type.'.php';
        }
        require_once $root.'/modules/ai/AiCore/src/Infrastructure/Clients/Commerce/HttpCommerceReservations.php';
        $http = new Client(['handler' => function (RequestInterface $request) use (&$loseFirstReply): PromiseInterface {
            $this->assertSame(0, DB::transactionLevel());
            $this->requests[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $response = $this->call($request->getMethod(), $request->getUri()->getPath(), server: [
                'HTTP_AUTHORIZATION' => $request->getHeaderLine('Authorization'),
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], content: (string) $request->getBody());
            $this->responses[] = ['status' => $response->getStatusCode(), 'body' => $response->json(),
                'replay' => (string) $response->headers->get('Edufy-Idempotent-Replay', '')];
            if ($loseFirstReply) {
                $loseFirstReply = false;
                $response->assertOk();
                $this->assertSame(0, DB::transactionLevel());
                throw new RequestException('Test-only reply loss after the real owner committed.', $request);
            }

            return Create::promiseFor(new Response($response->getStatusCode(), [
                'Content-Type' => 'application/json',
                'Edufy-Idempotent-Replay' => $response->headers->get('Edufy-Idempotent-Replay', ''),
            ], $response->getContent()));
        }]);

        return new HttpCommerceReservations(new WireClient(new ContractCatalog($root.'/contracts'),
            new OwnerEndpoint('ai', 'commerce', 'http://commerce.invalid', $bearer, testing: true), http: $http));
    }
}
