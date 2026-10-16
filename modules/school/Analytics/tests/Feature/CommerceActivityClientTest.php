<?php

declare(strict_types=1);

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Application\Sources\BillingSource;
use Analytics\Infrastructure\Clients\Commerce\HttpSchoolCreditActivity;
use Analytics\Infrastructure\Unavailable\CommerceCreditAccountResolver;
use Analytics\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\ResponseInterface;

uses(ServiceTestCase::class);

beforeEach(function (): void {
    $this->catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'commerce', 'school',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/school-credits-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->school = '01920000-0000-7000-8000-000000000001';
    $this->account = '01920000-0000-7000-8000-000000000011';
    $this->tenant = app(TenantContext::class);
    $this->client = new HttpSchoolCreditActivity(new WireClient($this->catalog, $this->double->endpoint()), $this->tenant);
    $this->rows = [];
    foreach ([['100.0000', '100.0000', 'plan_grant'], ['-25.0000', '75.0000', 'consume'], ['20.0000', '95.0000', 'purchase']] as $i => [$delta, $balance, $type]) {
        $this->rows[] = ['id' => '01920000-0000-7000-8000-00000000010'.($i + 1), 'account_id' => $this->account,
            'prev_entry_id' => $i === 0 ? null : $this->rows[$i - 1]['id'], 'seq' => $i + 1, 'delta' => $delta, 'balance_after' => $balance,
            'entry_type' => $type, 'created_at' => '2026-10-16T12:00:00.000000Z', 'reference_type' => null, 'reference_id' => null];
    }
});

afterEach(function (): void {
    $this->double->stop();
    putenv('SCHOOL_COMMERCE_URL');
    putenv('SCHOOL_COMMERCE_CREDENTIAL');
});

function creditOwnerPlan(?string $account, array $rows, ?int $next = null, int $through = 3): array
{
    return ['commerce.credit_account_resolver.resolve' => ['scenario' => 'success', 'data' => ['result' => $account]],
        'commerce.credit_ledger_query.entries_for' => ['scenario' => 'success', 'data' => ['result' => [
            'entries' => $rows, 'through_seq' => $through, 'next_after_seq' => $next,
        ]]]];
}

function schoolBurnRate(HttpSchoolCreditActivity $client): ?string
{
    return test()->tenant->runFor(new TenantKey('school', test()->school), fn () => (new BillingSource($client, $client))
        ->burnRatePercent(test()->school, new DateTimeImmutable('2026-10-16T00:00:00Z')));
}

/** The owner double still serves/validates every real HTTP reply; middleware only scripts its next answer. */
function pagedCreditClient(array $secondPlan, int $budget = 1000): HttpSchoolCreditActivity
{
    $stack = HandlerStack::create();
    $changed = false;
    $double = test()->double;
    $stack->push(Middleware::mapResponse(function (ResponseInterface $response) use (&$changed, $secondPlan, $double): ResponseInterface {
        $body = json_decode((string) $response->getBody(), true);
        if (! $changed && is_array($body['data']['result'] ?? null) && array_key_exists('entries', $body['data']['result'])) {
            $double->plan($secondPlan);
            $changed = true;
        }

        return $response;
    }));

    return new HttpSchoolCreditActivity(new WireClient(test()->catalog, $double->endpoint(), http: new Client(['handler' => $stack])), test()->tenant, $budget);
}

it('keeps the native burn-rate calculation using typed owner entries', function (): void {
    $this->double->plan(creditOwnerPlan($this->account, $this->rows));
    expect(schoolBurnRate($this->client))->toBe('20.83');
});

it('streams complete bounded pages under one frontier before returning the percentage', function (): void {
    $this->double->plan(creditOwnerPlan($this->account, [$this->rows[0]], 1));
    $client = pagedCreditClient(creditOwnerPlan($this->account, array_slice($this->rows, 1)));
    expect(schoolBurnRate($client))->toBe('20.83');
});

it('cannot return a partial percentage when a later owner page is unavailable', function (): void {
    $this->double->plan(creditOwnerPlan($this->account, [$this->rows[0]], 1));
    $client = pagedCreditClient(['commerce.credit_ledger_query.entries_for' => ['scenario' => 'unavailable']]);
    expect(fn () => schoolBurnRate($client))->toThrow(CapabilityUnavailable::class);
});

it('rejects a repeated cursor and an exhausted page budget', function (): void {
    $this->double->plan(creditOwnerPlan($this->account, [$this->rows[0]], 1));
    expect(fn () => schoolBurnRate($this->client))->toThrow(CapabilityUnavailable::class);
    $limited = new HttpSchoolCreditActivity(new WireClient($this->catalog, $this->double->endpoint()), $this->tenant, 1);
    expect(fn () => schoolBurnRate($limited))->toThrow(CapabilityUnavailable::class, 'page_budget_exhausted');
});

it('refuses a changed snapshot frontier', function (): void {
    $this->double->plan(creditOwnerPlan($this->account, [$this->rows[0]], 1));
    $client = pagedCreditClient(creditOwnerPlan($this->account, array_slice($this->rows, 1), through: 4));
    expect(fn () => schoolBurnRate($client))->toThrow(CapabilityUnavailable::class);
});

it('rejects another account or a different reporting window', function (): void {
    $wrong = $this->rows;
    $wrong[0]['account_id'] = $this->school;
    $this->double->plan(creditOwnerPlan($this->account, $wrong));
    expect(fn () => schoolBurnRate($this->client))->toThrow(CapabilityUnavailable::class);
    $wrong = $this->rows;
    $wrong[0]['created_at'] = '2026-10-15T12:00:00Z';
    $this->double->plan(creditOwnerPlan($this->account, $wrong));
    expect(fn () => schoolBurnRate($this->client))->toThrow(CapabilityUnavailable::class);
});

it('refuses malformed owner amounts or entry kinds', function (string $field, mixed $value): void {
    $rows = $this->rows;
    $rows[0][$field] = $value;
    $this->double->plan(creditOwnerPlan($this->account, $rows));
    expect(fn () => schoolBurnRate($this->client))->toThrow(CapabilityUnavailable::class);
})->with([['delta', 'not-numeric'], ['entry_type', 'unknown']]);

it('keeps an answered missing account and zero grants unknown rather than fabricating a percentage', function (): void {
    $this->double->plan(creditOwnerPlan(null, []));
    expect(schoolBurnRate($this->client))->toBeNull();
    $this->double->plan(creditOwnerPlan($this->account, [$this->rows[1]]));
    expect(schoolBurnRate($this->client))->toBeNull();
});

it('requires the explicit school and rejects a cross-school subject', function (): void {
    expect(fn () => $this->tenant->runFor(TenantKey::platform(), fn () => $this->client->resolve(new CreditGateSubject(schoolId: $this->school))))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->client->resolve(new CreditGateSubject(schoolId: $this->account))))
        ->toThrow(LogicException::class);
});

it('selects both configured reader bindings and names absent Commerce configuration', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('SCHOOL_COMMERCE_URL='.$endpoint->baseUrl);
    putenv('SCHOOL_COMMERCE_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(CreditAccountResolver::class))->toBeInstanceOf(HttpSchoolCreditActivity::class)
        ->and(app(CreditLedgerQuery::class))->toBeInstanceOf(HttpSchoolCreditActivity::class);
    putenv('SCHOOL_COMMERCE_URL');
    putenv('SCHOOL_COMMERCE_CREDENTIAL');
    expect(app(CreditAccountResolver::class))->toBeInstanceOf(CommerceCreditAccountResolver::class)
        ->and(app(CreditLedgerQuery::class))->toBeInstanceOf(CommerceCreditLedgerQuery::class);
});
