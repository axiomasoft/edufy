<?php

declare(strict_types=1);

namespace Analytics\Tests\Unit\Clients\Commerce;

use Analytics\Application\Ports\Commerce\CreditEntryType;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Sources\BillingSource;
use Analytics\Infrastructure\Clients\Commerce\HttpCreditLedger;
use Analytics\Infrastructure\Clients\Commerce\HttpSchoolCreditActivity;
use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/** Real WireClient and owner schemas with an in-memory HTTP transport; no SQL or production cutover. */
final class HttpCreditLedgerTest extends TestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const ACCOUNT = '01920000-0000-7000-8000-000000000011';

    private const ENTRY = '01920000-0000-7000-8000-000000000101';

    private TenantContextResolver $tenant;

    private WireClient $wire;

    private HttpCreditLedger $client;

    private Closure $answer;

    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = new TenantContextResolver;
        $this->answer = fn (array $body): mixed => isset($body['payload']['subject']) ? self::ACCOUNT : $this->page();
        $http = new Client(['handler' => function (RequestInterface $request): FulfilledPromise {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->requests[] = ['path' => $request->getUri()->getPath(), 'body' => $body];
            $result = ($this->answer)($body, $request);

            return new FulfilledPromise($result instanceof Response ? $result : new Response(200, [], json_encode([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
            ], JSON_THROW_ON_ERROR)));
        }]);
        $this->wire = new WireClient(new ContractCatalog(dirname(__DIR__, 7).'/contracts'), new OwnerEndpoint(
            'school', 'commerce', 'http://commerce.test', 'school-credit-ledger-unit-credential-000001', testing: true,
        ), http: $http);
        $this->client = new HttpCreditLedger($this->wire, $this->tenant);
    }

    public function test_resolves_the_school_account_through_the_consolidated_operation(): void
    {
        self::assertSame(self::ACCOUNT, $this->school(fn () => $this->client->resolve(new CreditGateSubject(self::SCHOOL))));
        self::assertSame('/internal/v1/credit-accounts/resolve', $this->requests[0]['path']);
        self::assertSame(['subject' => ['school_id' => self::SCHOOL, 'user_id' => null]], $this->requests[0]['body']['payload']);
        $this->assertScope(0, 'credit_accounts.resolve');
        $this->answer = fn (): mixed => null;
        self::assertNull($this->school(fn () => $this->client->resolve(new CreditGateSubject(self::SCHOOL))));
    }

    public function test_streams_typed_pages_with_the_same_frontier_window_and_exact_decimal_strings(): void
    {
        $this->answer = fn (array $body): array => $body['payload']['after_seq'] === 0
            ? $this->page([$this->entry(1)], 1, 3)
            : $this->page([$this->entry(3)], null, 3);
        $from = new DateTimeImmutable('2026-10-16T12:00:00.123456+04:00');
        $to = new DateTimeImmutable('2026-10-16T12:00:00.123457+04:00');
        $rows = $this->school(fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT, $from, $to), false));
        self::assertCount(2, $rows);
        self::assertSame([1, 3], array_column($rows, 'seq'));
        self::assertSame('9007199254740993.0001', $rows[0]->delta);
        self::assertSame('9007199254740993.0001', $rows[0]->balanceAfter);
        self::assertSame(CreditEntryType::PlanGrant, $rows[0]->entryType);
        self::assertSame($from->format('Y-m-d\TH:i:s.uP'), $rows[0]->createdAt->format('Y-m-d\TH:i:s.uP'));
        foreach ($this->requests as $i => $request) {
            self::assertSame('/internal/v1/ledger/read', $request['path']);
            self::assertSame([
                'account_id' => self::ACCOUNT, 'from' => $from->format('Y-m-d\TH:i:s.uP'), 'to' => $to->format('Y-m-d\TH:i:s.uP'),
                'after_seq' => $i === 0 ? 0 : 1, 'through_seq' => $i === 0 ? null : 3, 'limit' => 500, 'reference' => null,
            ], $request['body']['payload']);
            $this->assertScope($i, 'ledger.read');
        }
    }

    public function test_preserves_burn_rate_and_unknown_results(): void
    {
        $source = new BillingSource($this->client, $this->client);
        $date = new DateTimeImmutable('2026-10-16T00:00:00+04:00');
        $this->answer = fn (array $body): mixed => isset($body['payload']['subject']) ? self::ACCOUNT : $this->page([
            array_replace($this->entry(1), ['delta' => '120.0000']),
            array_replace($this->entry(2), ['delta' => '-25.0000', 'entry_type' => 'consume']),
        ], through: 2);
        self::assertSame('20.83', $this->school(fn () => $source->burnRatePercent(self::SCHOOL, $date)));
        $this->answer = fn (array $body): mixed => isset($body['payload']['subject']) ? self::ACCOUNT : $this->page();
        self::assertNull($this->school(fn () => $source->burnRatePercent(self::SCHOOL, $date)));
        $this->answer = fn (): mixed => null;
        $before = count($this->requests);
        self::assertNull($this->school(fn () => $source->burnRatePercent(self::SCHOOL, $date)));
        self::assertCount($before + 1, $this->requests);
    }

    #[DataProvider('invalidPages')]
    public function test_rejects_untrusted_pages_before_exposing_entries(string $mutation): void
    {
        $this->answer = function () use ($mutation): mixed {
            $page = $this->page([$this->entry(1)], through: 1);
            match ($mutation) {
                'school' => $page['school_holder_id'] = self::ACCOUNT,
                'missing school' => $page['school_holder_id'] = null,
                'reference' => $page['consume_entry_id'] = self::ENTRY,
                'account' => $page['entries'][0]['account_id'] = self::SCHOOL,
                'sequence' => $page['entries'][] = $this->entry(1),
                'frontier' => $page['through_seq'] = 0,
                'cursor' => $page['next_after_seq'] = 2,
                'empty cursor' => $page = $this->page([], 1, 1),
                'date' => $page['entries'][0]['created_at'] = '2026-10-15T00:00:00Z',
                'amount' => $page['entries'][0]['delta'] = '0.00001',
                'numeric amount' => $page['entries'][0]['balance_after'] = 1.5,
                'entry type' => $page['entries'][0]['entry_type'] = 'unknown',
                'unanswered' => $page = null,
            };

            return $page;
        };
        $this->expectException(CapabilityUnavailable::class);
        $this->school(fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT,
            new DateTimeImmutable('2026-10-16T00:00:00+04:00'), new DateTimeImmutable('2026-10-16T23:59:59+04:00'))));
    }

    public static function invalidPages(): array
    {
        return array_map(fn (string $case): array => [$case], [
            'school', 'missing school', 'reference', 'account', 'sequence', 'frontier', 'cursor', 'empty cursor',
            'date', 'amount', 'numeric amount', 'entry type', 'unanswered',
        ]);
    }

    #[DataProvider('laterPageFailures')]
    public function test_cannot_return_partial_analytics_after_a_later_page_failure(string $failure): void
    {
        $this->answer = function (array $body) use ($failure): mixed {
            if (isset($body['payload']['subject'])) {
                return self::ACCOUNT;
            }
            if ($body['payload']['after_seq'] === 0) {
                return $this->page([array_replace($this->entry(1), ['delta' => '100.0000'])], 1, 3);
            }

            return match ($failure) {
                'unavailable' => new Response(503, [], '{}'),
                'frontier changed' => $this->page([$this->entry(2)], through: 4),
                'repeated cursor' => $this->page([$this->entry(1)], 1, 3),
                'budget' => throw new LogicException('The budget should prevent this request.'),
            };
        };
        $client = new HttpCreditLedger($this->wire, $this->tenant, $failure === 'budget' ? 1 : 1000);
        $this->expectException(CapabilityUnavailable::class);
        $this->school(fn () => (new BillingSource($client, $client))->burnRatePercent(self::SCHOOL, new DateTimeImmutable('2026-10-16')));
    }

    public static function laterPageFailures(): array
    {
        return [['unavailable'], ['frontier changed'], ['repeated cursor'], ['budget']];
    }

    #[DataProvider('ownerFailures')]
    public function test_owner_failures_remain_unavailable_without_retries(string $method, int $status): void
    {
        $this->answer = static function (array $body, RequestInterface $request) use ($status): Response {
            if ($status === 0) {
                throw new RequestException('Reply lost', $request);
            }

            return new Response($status, [], '{}');
        };
        try {
            $this->school(fn () => $method === 'resolve' ? $this->client->resolve(new CreditGateSubject(self::SCHOOL))
                : iterator_to_array($this->client->entriesFor(self::ACCOUNT)));
            self::fail('The owner did not answer with usable facts.');
        } catch (CapabilityUnavailable) {
            self::assertCount(1, $this->requests);
        }
    }

    public static function ownerFailures(): array
    {
        return [['resolve', 403], ['resolve', 503], ['resolve', 0], ['entries', 403], ['entries', 503], ['entries', 0]];
    }

    public function test_rejects_platform_and_cross_school_subjects_before_http(): void
    {
        foreach (['resolve', 'entries'] as $method) {
            try {
                $this->tenant->runFor(TenantKey::platform(), fn () => $method === 'resolve'
                    ? $this->client->resolve(new CreditGateSubject(self::SCHOOL)) : iterator_to_array($this->client->entriesFor(self::ACCOUNT)));
                self::fail('An explicit school is required.');
            } catch (CapabilityUnavailable) {
                self::assertSame([], $this->requests);
            }
        }
        $this->expectException(LogicException::class);
        $this->school(fn () => $this->client->resolve(new CreditGateSubject(self::ACCOUNT)));
    }

    public function test_rechecks_the_school_before_each_page(): void
    {
        $this->answer = fn (): array => $this->page([$this->entry(1)], 1, 2);
        $entries = $this->client->entriesFor(self::ACCOUNT);
        $this->school(fn () => $entries->rewind());
        self::assertCount(1, $this->requests);
        $this->expectException(LogicException::class);
        $this->tenant->runFor(new TenantKey('school', self::ACCOUNT), fn () => $entries->next());
    }

    public function test_rejects_a_reversed_window_before_http(): void
    {
        try {
            $this->school(fn () => iterator_to_array($this->client->entriesFor(self::ACCOUNT,
                new DateTimeImmutable('2026-10-17'), new DateTimeImmutable('2026-10-16'))));
            self::fail('The reporting window must be ordered.');
        } catch (CapabilityUnavailable) {
            self::assertSame([], $this->requests);
        }
    }

    public function test_keeps_the_existing_adapter_on_its_current_operations(): void
    {
        $legacy = new HttpSchoolCreditActivity($this->wire, $this->tenant);
        $this->answer = fn (array $body): mixed => isset($body['payload']['subject']) ? self::ACCOUNT
            : ['entries' => [], 'through_seq' => 0, 'next_after_seq' => null];
        self::assertSame(self::ACCOUNT, $this->school(fn () => $legacy->resolve(new CreditGateSubject(self::SCHOOL))));
        self::assertSame([], $this->school(fn () => iterator_to_array($legacy->entriesFor(self::ACCOUNT))));
        self::assertSame(['/internal/v1/credit-account-resolver/resolve', '/internal/v1/credit-ledger-query/entries-for'], array_column($this->requests, 'path'));
    }

    private function school(Closure $operation): mixed
    {
        return $this->tenant->runFor(new TenantKey('school', self::SCHOOL), $operation);
    }

    private function assertScope(int $index, string $purpose): void
    {
        self::assertSame(['type' => 'school', 'owner' => 'commerce', 'id' => self::SCHOOL, 'purpose' => $purpose], $this->requests[$index]['body']['scope']);
    }

    private function page(array $entries = [], ?int $next = null, int $through = 0): array
    {
        return ['entries' => $entries, 'through_seq' => $through, 'next_after_seq' => $next, 'consume_entry_id' => null, 'school_holder_id' => self::SCHOOL];
    }

    private function entry(int $seq): array
    {
        return ['id' => substr(self::ENTRY, 0, -1).$seq, 'account_id' => self::ACCOUNT, 'prev_entry_id' => $seq === 1 ? null : self::ENTRY,
            'seq' => $seq, 'delta' => '9007199254740993.0001', 'balance_after' => '9007199254740993.0001', 'entry_type' => 'plan_grant',
            'created_at' => '2026-10-16T12:00:00.123456+04:00', 'reference_type' => null, 'reference_id' => null];
    }
}
