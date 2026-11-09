<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit\Clients\Commerce;

use AiCore\Application\Ports\Commerce\BillingMetrics;
use AiCore\Application\Ports\Commerce\CreditGate;
use AiCore\Application\Ports\Commerce\CreditLedger;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\CreditReservations;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Clients\Commerce\OutboxBillingMetrics;
use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/** Real WireClient/schema validation with a deterministic HTTP transport; no app, SQL or provider calls. */
final class HttpBillingClientTest extends TestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const ACCOUNT = '01920000-0000-7000-8000-000000000002';

    private const RESERVATION = '01920000-0000-7000-8000-000000000003';

    private const OPERATION = '01920000-0000-7000-8000-000000000004';

    private const ENTRY = '01920000-0000-7000-8000-000000000005';

    private TenantContextResolver $tenant;

    private WireClient $wire;

    private HttpBillingClient $client;

    private Closure $respond;

    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = new TenantContextResolver;
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, [
            'reservation_id' => self::RESERVATION, 'lease_expires_at' => '2026-10-27T20:00:00Z',
        ]);
        $http = new Client(['handler' => function (RequestInterface $request): FulfilledPromise {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->requests[] = ['path' => $request->getUri()->getPath(), 'body' => $body];

            return new FulfilledPromise(($this->respond)($request, $body));
        }]);
        $this->wire = new WireClient(new ContractCatalog(self::root().'/contracts'), new OwnerEndpoint(
            'ai', 'commerce', 'http://commerce.test', 'billing-consumer-unit-credential-000001', testing: true,
        ), http: $http);
        $this->client = new HttpBillingClient($this->wire, $this->tenant);
    }

    public function test_composes_the_consumer_capabilities_without_a_second_ledger_write(): void
    {
        foreach ([CreditGate::class, CreditReservations::class, CreditLedger::class, CreditLedgerQuery::class, EntitlementPort::class] as $port) {
            self::assertInstanceOf($port, $this->client);
        }
        $answer = $this->school(fn () => $this->reserve());
        self::assertSame('reserved', $answer->outcome);
        self::assertSame(self::RESERVATION, $answer->reservationId);
        self::assertSame(['minor_units' => 12345, 'unit' => 'XCR'], $this->requests[0]['body']['payload']['amount']);
        self::assertSame(self::OPERATION, $this->requests[0]['body']['operation_id']);
        self::assertSame('platform', $this->requests[0]['body']['scope']['type']);
        self::assertCount(1, $this->requests);
    }

    public function test_reserve_sends_exact_minor_units_past_the_float_mantissa(): void
    {
        $this->school(fn () => $this->client->reserve(self::OPERATION, 'school:'.self::SCHOOL, 9007199254740993, 'ai.run:lesson_summary', 900));
        self::assertSame(['minor_units' => 9007199254740993, 'unit' => 'XCR'], $this->requests[0]['body']['payload']['amount']);
    }

    public function test_reserve_timeout_retains_custody_and_retries_the_same_intent_without_release(): void
    {
        $holds = [];
        $this->respond = function (RequestInterface $request, array $body) use (&$holds): Response {
            $holds[$body['operation_id']] = self::RESERVATION;
            if (count($this->requests) === 1) {
                throw new RequestException('Lost reserve response after owner apply.', $request);
            }

            return $this->success($body, ['reservation_id' => self::RESERVATION, 'lease_expires_at' => '2026-10-27T20:00:00Z']);
        };
        $this->school(function () use (&$holds): void {
            self::assertSame('unknown', $this->reserve()->outcome);
            self::assertSame('reserved', $this->reserve()->outcome);
            self::assertCount(1, $holds);
        });
        self::assertSame(['/internal/v1/reservations/reserve', '/internal/v1/reservations/reserve'], array_column($this->requests, 'path'));
        self::assertSame($this->requests[0]['body']['payload'], $this->requests[1]['body']['payload']);
        self::assertSame($this->requests[0]['body']['operation_id'], $this->requests[1]['body']['operation_id']);
    }

    public function test_repeated_capture_preserves_the_owner_receipt_key_and_one_posting_after_a_lost_reply(): void
    {
        $receipts = [];
        $postings = 0;
        $this->respond = function (RequestInterface $request, array $body) use (&$receipts, &$postings): Response {
            // Owner transport fixture: replay protection is owned by Commerce, never a consumer memory cache.
            if (! isset($receipts[$body['operation_id']])) {
                $postings++;
                $receipts[$body['operation_id']] = $body['payload'];
                throw new RequestException('Lost capture response after owner commit.', $request);
            }
            self::assertSame($receipts[$body['operation_id']], $body['payload']);

            return $this->success($body, ['reservation_id' => self::RESERVATION, 'state' => 'captured']);
        };
        self::assertSame('unknown', $this->client->capture(self::OPERATION, self::RESERVATION, 1)->outcome);
        // Reconstructing the consumer cannot lose or regenerate the operation id.
        $retry = new HttpBillingClient($this->wire, $this->tenant);
        self::assertSame('captured', $retry->capture(self::OPERATION, self::RESERVATION, 1)->outcome);
        self::assertSame(1, $postings);
        self::assertSame(['/internal/v1/reservations/capture', '/internal/v1/reservations/capture'], array_column($this->requests, 'path'));
        self::assertSame(['minor_units' => 1, 'unit' => 'XCR'], $this->requests[0]['body']['payload']['amount']);
    }

    public function test_pending_reserve_is_unknown_even_when_it_contains_a_reservation(): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, [
            'reservation_id' => self::RESERVATION, 'lease_expires_at' => '2026-10-27T20:00:00Z',
        ], 'pending');
        self::assertSame('unknown', $this->school(fn () => $this->reserve())->outcome);
        self::assertCount(1, $this->requests);
    }

    #[DataProvider('reservationFailures')]
    public function test_reservation_failures_preserve_decision_vs_uncertainty(string $code, string $outcome, bool $retryable, string $expected): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->failure($body, $code, $outcome, $retryable);
        self::assertSame($expected, $this->school(fn () => $this->reserve())->outcome);
        self::assertCount(1, $this->requests);
    }

    public static function reservationFailures(): array
    {
        return [
            'decided refusal' => ['forbidden', 'not_applied', false, 'rejected'],
            'retryable unavailable' => ['unavailable', 'not_applied', true, 'unknown'],
            'commit uncertain' => ['unavailable', 'unknown', false, 'unknown'],
            'applied error' => ['unavailable', 'applied', false, 'unknown'],
        ];
    }

    public function test_status_without_a_reserved_lease_is_unknown_and_not_a_type_error(): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, [
            'reservation_id' => self::RESERVATION, 'state' => 'reserved', 'lease_expires_at' => null,
        ]);
        self::assertSame('unknown', $this->client->status(self::RESERVATION)->outcome);
    }

    #[DataProvider('settlements')]
    public function test_settlement_requires_the_requested_reservation_and_state(string $method, string $state, string $id, string $expected): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, ['reservation_id' => $id, 'state' => $state]);
        $answer = $method === 'capture'
            ? $this->client->capture(self::OPERATION, self::RESERVATION, 10000)
            : $this->client->release(self::OPERATION, self::RESERVATION);
        self::assertSame($expected, $answer->outcome);
    }

    public static function settlements(): array
    {
        return [
            ['capture', 'captured', self::RESERVATION, 'captured'],
            ['capture', 'released', self::RESERVATION, 'unknown'],
            ['capture', 'captured', self::ACCOUNT, 'unknown'],
            ['release', 'released', self::RESERVATION, 'released'],
            ['release', 'captured', self::RESERVATION, 'unknown'],
        ];
    }

    public function test_renew_uses_the_supplied_operation_id_and_lease_without_settling(): void
    {
        $answer = $this->client->renew(self::OPERATION, self::RESERVATION, 900);
        self::assertSame('reserved', $answer->outcome);
        self::assertSame(self::OPERATION, $this->requests[0]['body']['operation_id']);
        self::assertSame(['reservation_id' => self::RESERVATION, 'lease_seconds' => 900], $this->requests[0]['body']['payload']);
    }

    public function test_ledger_pages_keep_the_frontier_scope_and_exact_decimal_strings(): void
    {
        $this->respond = function (RequestInterface $request, array $body): Response {
            $after = $body['payload']['after_seq'];

            return $this->success($body, $this->page([$this->entry($after + 1)], $after === 0 ? 1 : null));
        };
        $rows = $this->school(fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT)));
        self::assertCount(2, $rows);
        self::assertSame('-0.0001', $rows[0]->delta);
        self::assertSame('900719925474.0993', $rows[0]->balanceAfter);
        self::assertSame(2, $rows[1]->seq);
        self::assertSame('school', $this->requests[0]['body']['scope']['type']);
        self::assertSame(self::SCHOOL, $this->requests[0]['body']['scope']['id']);
        self::assertSame('/internal/v1/ledger/read', $this->requests[0]['path']);
        self::assertNull($this->requests[0]['body']['payload']['through_seq']);
        self::assertNull($this->requests[0]['body']['payload']['reference']);
        self::assertSame(2, $this->requests[1]['body']['payload']['through_seq']);
    }

    #[DataProvider('invalidPages')]
    public function test_ledger_refuses_wrong_owner_rows_scopes_and_cursors(string $fault): void
    {
        $this->respond = function (RequestInterface $request, array $body) use ($fault): Response {
            $page = $this->page([$this->entry(1)]);
            match ($fault) {
                'school' => $page['school_holder_id'] = self::ACCOUNT,
                'account' => $page['entries'][0]['account_id'] = self::SCHOOL,
                'cursor' => $page['next_after_seq'] = 2,
                'amount' => $page['entries'][0]['delta'] = -0.0001,
                'reference' => $page['consume_entry_id'] = self::ENTRY,
            };

            return $this->success($body, $page);
        };
        $this->expectException(CapabilityUnavailable::class);
        $this->school(fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT)));
    }

    public static function invalidPages(): array
    {
        return array_map(static fn (string $fault): array => [$fault], ['school', 'account', 'cursor', 'amount', 'reference']);
    }

    public function test_ledger_stops_on_a_changed_frontier_and_a_page_budget(): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, $this->page([$this->entry(1)], 1));
        $bounded = new HttpBillingClient($this->wire, $this->tenant, maxPages: 1);
        try {
            $this->school(fn () => iterator_to_array($bounded->entriesFor(self::ACCOUNT)));
            self::fail('Page budget must fail closed.');
        } catch (CapabilityUnavailable) {
            self::assertCount(1, $this->requests);
        }
        $this->requests = [];
        $this->respond = function (RequestInterface $request, array $body): Response {
            $after = $body['payload']['after_seq'];
            $page = $this->page([$this->entry($after + 1)], $after === 0 ? 1 : null);
            $page['through_seq'] = $after === 0 ? 2 : 3;

            return $this->success($body, $page);
        };
        $this->expectException(CapabilityUnavailable::class);
        $this->school(fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT)));
    }

    public function test_reversed_reporting_window_sends_no_request(): void
    {
        try {
            $this->school(fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT, new DateTimeImmutable('2026-10-28'), new DateTimeImmutable('2026-10-27'))));
            self::fail('A reversed window must be refused.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->requests);
        }
    }

    public function test_account_and_reference_reads_use_consolidated_owner_operations(): void
    {
        $this->respond = function (RequestInterface $request, array $body): Response {
            $result = $this->page([]);
            $result['consume_entry_id'] = $body['payload']['reference'] === null ? null : self::ENTRY;

            return $this->success($body, $result);
        };
        $this->school(function (): void {
            self::assertSame(self::ENTRY, $this->client->consumeEntryId(self::ACCOUNT, 'ai_task', self::OPERATION));
            self::assertSame(self::SCHOOL, $this->client->schoolHolderId(self::ACCOUNT));
        });
        self::assertSame(['type' => 'ai_task', 'id' => self::OPERATION], $this->requests[0]['body']['payload']['reference']);
        self::assertSame(self::ACCOUNT, $this->requests[0]['body']['payload']['account_id']);
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, self::ACCOUNT);
        self::assertSame(self::ACCOUNT, $this->school(fn () => $this->client->resolveAccount(self::SCHOOL)));
        self::assertSame('/internal/v1/credit-accounts/resolve', $this->requests[2]['path']);
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, null);
        self::assertNull($this->school(fn () => $this->client->resolveAccount(self::SCHOOL)));
    }

    public function test_entitlements_are_current_owner_decisions_without_a_positive_cache(): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->success($body, count($this->requests) === 1);
        $this->school(function (): void {
            self::assertTrue($this->client->isAgentEnabled(self::SCHOOL, 'lesson_summary'));
            self::assertFalse($this->client->isAgentEnabled(self::SCHOOL, 'lesson_summary'));
        });
        self::assertCount(2, $this->requests);
    }

    #[DataProvider('unansweredReads')]
    public function test_unanswered_reads_never_become_false_null_or_empty(string $method, string $scenario): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => match ($scenario) {
            'pending' => $this->success($body, $method === 'entitlement' ? true : self::ACCOUNT, 'pending'),
            'malformed' => $this->success($body, 'yes'),
            default => $this->failure($body, 'unavailable', 'unknown', true),
        };
        $this->expectException(CapabilityUnavailable::class);
        $this->school(fn () => match ($method) {
            'entitlement' => $this->client->isAgentEnabled(self::SCHOOL, 'lesson_summary'),
            'account' => $this->client->resolveAccount(self::SCHOOL),
            'ledger' => iterator_to_array($this->client->entriesFor(self::ACCOUNT)),
        });
    }

    public static function unansweredReads(): array
    {
        return [['entitlement', 'pending'], ['entitlement', 'malformed'], ['entitlement', 'unavailable'], ['account', 'pending'], ['account', 'unavailable'], ['ledger', 'unavailable']];
    }

    #[DataProvider('foreignRequests')]
    public function test_foreign_school_requests_stop_before_http(string $method): void
    {
        try {
            $this->school(fn () => match ($method) {
                'reserve' => $this->client->reserve(self::OPERATION, 'school:'.self::ACCOUNT, 1, 'ai.run', 900),
                'account' => $this->client->resolveAccount(self::ACCOUNT),
                'entitlement' => $this->client->isAgentEnabled(self::ACCOUNT, 'lesson_summary'),
            });
            self::fail('Foreign school must be refused.');
        } catch (CapabilityUnavailable|LogicException) {
            self::assertSame([], $this->requests);
        }
    }

    public static function foreignRequests(): array
    {
        return [['reserve'], ['account'], ['entitlement']];
    }

    public function test_platform_cannot_read_a_school_ledger(): void
    {
        try {
            $this->tenant->runFor(TenantKey::platform(), fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT)));
            self::fail('An explicit school must be required.');
        } catch (CapabilityUnavailable) {
            self::assertSame([], $this->requests);
        }
    }

    public function test_invalid_reservation_reference_names_the_commerce_operation_without_http(): void
    {
        try {
            $this->school(fn () => $this->client->reserve(self::OPERATION, self::ACCOUNT, 1, 'ai.run:lesson_summary', 900));
            self::fail('An explicit school account reference must be required.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('commerce.reservations.reserve', $error->operation);
            self::assertSame('commerce', $error->owner);
            self::assertSame('school_account_reference_required', $error->reason);
            self::assertSame([], $this->requests);
        }
    }

    public function test_billing_read_failures_name_the_attempted_owner_operation(): void
    {
        $this->respond = fn (RequestInterface $request, array $body): Response => $this->failure($body, 'unavailable', 'not_applied', true);
        foreach (['commerce.credit_accounts.resolve' => fn () => $this->client->resolveAccount(self::SCHOOL),
            'commerce.ledger.read' => fn () => $this->client->schoolHolderId(self::ACCOUNT)] as $operation => $read) {
            try {
                $this->school($read);
                self::fail('Unavailable reads must fail closed.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame($operation, $error->operation);
                self::assertSame('commerce', $error->owner);
                self::assertSame('unavailable', $error->reason);
            }
        }
        self::assertCount(2, $this->requests);
    }

    public function test_platform_billing_refusals_identify_the_attempted_operation_before_http(): void
    {
        foreach (['commerce.reservations.reserve' => fn () => $this->reserve(),
            'commerce.ledger.read' => fn () => $this->client->schoolHolderId(self::ACCOUNT)] as $operation => $read) {
            try {
                $this->tenant->runFor(TenantKey::platform(), $read);
                self::fail('An explicit school must be required.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame($operation, $error->operation);
                self::assertSame('commerce', $error->owner);
                self::assertSame('explicit_school_required', $error->reason);
            }
        }
        self::assertSame([], $this->requests);
    }

    public function test_no_financial_http_leaves_a_local_transaction(): void
    {
        WireClient::refuseInsideTransaction(static fn (): bool => true);
        try {
            self::assertSame('rejected', $this->school(fn () => $this->reserve())->outcome);
            self::assertSame([], $this->requests);
        } finally {
            WireClient::refuseInsideTransaction(null);
        }
    }

    public function test_billing_metrics_publish_the_existing_scoped_fact_without_http_or_money_changes(): void
    {
        $document = json_decode(file_get_contents(self::root().'/modules/ai/AiCore/resources/events-registry.json'), true, flags: JSON_THROW_ON_ERROR);
        $registry = new LocalEventRegistry(new Container, ['AiCore' => $document]);
        $bus = $this->createMock(EventBus::class);
        $bus->expects(self::exactly(2))->method('publish')->with(self::callback(function (DomainEvent $event): bool {
            self::assertSame('aicore.credit.bijection_repair', $event::name());
            self::assertSame(self::OPERATION, $event->eventId);
            self::assertSame(self::SCHOOL, $event->schoolId);
            self::assertSame(['kind' => 'task_backfill', 'account_id' => self::ACCOUNT, 'task_id' => self::OPERATION, 'entry_id' => self::ENTRY], $event->jsonSerialize()['payload']);

            return true;
        }));
        $metrics = new OutboxBillingMetrics($bus, $registry, $this->tenant);
        self::assertInstanceOf(BillingMetrics::class, $metrics);
        $this->school(fn () => $metrics->recordBijectionRepair(self::OPERATION, 'task_backfill', self::ACCOUNT, self::OPERATION, self::ENTRY));
        $retry = new OutboxBillingMetrics($bus, $registry, $this->tenant);
        $this->school(fn () => $retry->recordBijectionRepair(self::OPERATION, 'task_backfill', self::ACCOUNT, self::OPERATION, self::ENTRY));
        self::assertSame([], $this->requests);
    }

    #[DataProvider('invalidRepairFacts')]
    public function test_invalid_billing_metrics_never_publish(string $kind, string $account, string $scope): void
    {
        $bus = $this->createMock(EventBus::class);
        $bus->expects(self::never())->method('publish');
        $registry = $this->createStub(EventRegistry::class);
        $metrics = new OutboxBillingMetrics($bus, $registry, $this->tenant);
        $this->expectException(InvalidArgumentException::class);
        $this->tenant->runFor(new TenantKey($scope, self::SCHOOL), fn () => $metrics->recordBijectionRepair(self::OPERATION, $kind, $account, self::OPERATION, self::ENTRY));
    }

    public static function invalidRepairFacts(): array
    {
        return [['automatic_debit', self::ACCOUNT, 'school'], ['task_backfill', 'bad-account', 'school'], ['task_backfill', self::ACCOUNT, 'person']];
    }

    private function school(callable $operation): mixed
    {
        return $this->tenant->runFor(new TenantKey('school', self::SCHOOL), $operation);
    }

    private function reserve(): ReservationAnswer
    {
        return $this->client->reserve(self::OPERATION, 'school:'.self::SCHOOL, 12345, 'ai.run:lesson_summary', 900);
    }

    private function success(array $request, mixed $result, string $status = 'done'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $request['operation_id'], 'status' => $status, 'revision' => null, 'data' => ['result' => $result],
        ], JSON_THROW_ON_ERROR));
    }

    private function failure(array $request, string $code, string $outcome, bool $retryable): Response
    {
        return new Response($code === 'forbidden' ? 403 : 503, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $request['operation_id'], 'correlation_id' => $request['correlation_id'], 'code' => $code,
            'outcome' => $outcome, 'retryable' => $retryable, 'details' => [],
        ], JSON_THROW_ON_ERROR));
    }

    private function entry(int $seq): array
    {
        return ['id' => self::ENTRY, 'account_id' => self::ACCOUNT, 'prev_entry_id' => null, 'seq' => $seq,
            'delta' => '-0.0001', 'balance_after' => '900719925474.0993', 'entry_type' => 'consume', 'created_at' => '2026-10-27T18:00:00Z',
            'reference_type' => 'bil_reservation', 'reference_id' => self::RESERVATION];
    }

    private function page(array $entries, ?int $next = null): array
    {
        return ['entries' => $entries, 'through_seq' => 2, 'next_after_seq' => $next, 'consume_entry_id' => null, 'school_holder_id' => self::SCHOOL];
    }

    private static function root(): string
    {
        for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/commerce')) {
                return $dir;
            }
        }
        throw new LogicException('Commerce contracts not found.');
    }
}
