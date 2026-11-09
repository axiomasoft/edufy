<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Reconciliation\CreditSpendReport;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

uses(RefreshDatabase::class)->group('AiCoreReconciliation');

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->seed(AiAgentsSeeder::class);
    $this->tenant = app(TenantContext::class);
    $this->school = SchoolRef::create()->id;
    $this->account = (string) Str::uuid7();
    $this->catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'commerce', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-spend-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new HttpBillingClient(new WireClient($this->catalog, $this->double->endpoint()), $this->tenant);
    $this->commerceEnv = ['AI_COMMERCE_URL' => getenv('AI_COMMERCE_URL'), 'AI_COMMERCE_CREDENTIAL' => getenv('AI_COMMERCE_CREDENTIAL')];
});

afterEach(function (): void {
    $this->double->stop();
    $this->tenant->clear();
    foreach ($this->commerceEnv as $name => $value) {
        putenv($value === false ? $name : $name.'='.$value);
    }
});

/** Answered Commerce facts, not an in-process ledger implementation. */
function spendEntry(int $seq, string $delta, string $type = 'consume', ?string $referenceType = null, ?string $referenceId = null): array
{
    return ['id' => (string) Str::uuid7(), 'account_id' => test()->account, 'prev_entry_id' => null, 'seq' => $seq,
        'delta' => $delta, 'balance_after' => '40.0000', 'entry_type' => $type, 'created_at' => '2026-10-16T12:00:00.000000Z',
        'reference_type' => $referenceType, 'reference_id' => $referenceId];
}

function spendPage(array $entries, ?int $next = null, int $through = 3): array
{
    return ['commerce.ledger.read' => ['scenario' => 'success', 'data' => ['result' => [
        'entries' => $entries, 'through_seq' => $through, 'next_after_seq' => $next,
        'consume_entry_id' => null, 'school_holder_id' => test()->school,
    ]]]];
}

function spendTask(string $code, string $cost, ?string $reservation = null, AiTaskStatus $status = AiTaskStatus::Completed, ?string $school = null): AiTask
{
    $school ??= test()->school;

    return test()->tenant->runFor(new TenantKey('school', $school), function () use ($code, $cost, $reservation, $status, $school): AiTask {
        $agent = AiAgent::query()->where('code', $code)->firstOrFail();

        return AiTask::factory()->create(['school_id' => $school, 'agent_id' => $agent->id, 'agent_code' => $code,
            'status' => $status, 'credits_cost' => $cost, 'credit_account_id' => $reservation === null ? test()->account : null,
            'reservation_id' => $reservation, 'finished_at' => $status === AiTaskStatus::Completed ? now() : null]);
    });
}

function aiSpendReport(?HttpBillingClient $client = null): array
{
    return test()->tenant->runFor(new TenantKey('school', test()->school), fn (): array => (new CreditSpendReport($client ?? test()->client))->execute(
        test()->account, new DateTimeImmutable('2026-10-16T00:00:00Z'), new DateTimeImmutable('2026-10-16T23:59:59Z'),
    ));
}

function spendClientAfter(array $second, int $budget = 1000): HttpBillingClient
{
    $stack = HandlerStack::create();
    $changed = false;
    $double = test()->double;
    $stack->push(Middleware::mapResponse(function (ResponseInterface $response) use (&$changed, $double, $second): ResponseInterface {
        if (! $changed) {
            $double->plan($second);
            $changed = true;
        }

        return $response;
    }));

    return new HttpBillingClient(new WireClient(test()->catalog, $double->endpoint(), http: new Client(['handler' => $stack])), test()->tenant, $budget);
}

it('aggregates native task spend by agent and matches the Commerce consume total', function (): void {
    $a = spendTask('homework_check', '2.0000');
    $b = spendTask('recommendations', '3.0000');
    $morph = (new AiTask)->getMorphClass();
    $this->double->plan(spendPage([spendEntry(1, '50.0000', 'plan_grant'), spendEntry(2, '-2.0000', referenceType: $morph, referenceId: $a->id),
        spendEntry(3, '-3.0000', referenceType: $morph, referenceId: $b->id)]));
    $report = aiSpendReport();
    expect($report['total_consume'])->toBe('5.0000')
        ->and(collect($report['rows'])->sum(fn (array $row): float => (float) $row['credits']))->toBe(5.0)
        ->and(collect($report['rows'])->pluck('agent_code')->all())->toContain('homework_check', 'recommendations');
});

it('attributes a confirmed reservation capture even while native result finalization is pending', function (): void {
    $reservation = (string) Str::uuid7();
    spendTask('homework_check', '2.0000', $reservation, AiTaskStatus::Running);
    $this->double->plan(spendPage([spendEntry(1, '-2.0000', referenceType: 'bil_reservation', referenceId: $reservation)]));
    $report = aiSpendReport();
    expect($report['total_consume'])->toBe('2.0000')->and($report['rows'][0]['agent_code'])->toBe('homework_check')
        ->and($report['rows'][0]['task_count'])->toBe(1);
});

it('refuses ambiguous local reservation attribution instead of picking a task', function (): void {
    $reservation = (string) Str::uuid7();
    spendTask('homework_check', '2.0000', $reservation);
    spendTask('recommendations', '2.0000', $reservation);
    $this->double->plan(spendPage([spendEntry(1, '-2.0000', referenceType: 'bil_reservation', referenceId: $reservation)]));
    expect(fn () => aiSpendReport())->toThrow(LogicException::class, 'Ambiguous native reservation');
});

it('never reads another schools task identity when a reservation reference has no local match', function (): void {
    $reservation = (string) Str::uuid7();
    spendTask('homework_check', '2.0000', $reservation, school: SchoolRef::create()->id);
    $this->double->plan(spendPage([spendEntry(1, '-2.0000', referenceType: 'bil_reservation', referenceId: $reservation)]));
    $report = aiSpendReport();
    expect($report['total_consume'])->toBe('2.0000')->and($report['rows'][0])->toBe([
        'agent_code' => 'unknown', 'student_id' => null, 'initiated_by' => null, 'credits' => '2.0000', 'task_count' => 1,
    ]);
});

it('keeps unmatched or differently typed references unknown without querying malformed UUIDs', function (): void {
    $a = spendTask('homework_check', '2.0000');
    $this->double->plan(spendPage([
        spendEntry(1, '-2.0000', referenceType: (new AiTask)->getMorphClass(), referenceId: $a->id),
        spendEntry(2, '-1.0000', referenceType: 'other_owner_object', referenceId: $a->id),
        spendEntry(3, '-1.0000', referenceType: 'bil_reservation', referenceId: 'not-a-uuid'),
    ]));
    $report = aiSpendReport();
    $rows = collect($report['rows'])->keyBy('agent_code');
    expect($report['total_consume'])->toBe('4.0000')->and($rows['homework_check']['credits'])->toBe('2.0000')
        ->and($rows['unknown']['credits'])->toBe('2.0000');
});

it('finishes every owner page before returning a report', function (): void {
    $this->double->plan(spendPage([spendEntry(1, '-2.0000')], 1));
    $client = spendClientAfter(spendPage([spendEntry(2, '-3.0000')]));
    expect(aiSpendReport($client)['total_consume'])->toBe('5.0000');
});

it('refuses a later unavailable page instead of returning a partial report', function (): void {
    $this->double->plan(spendPage([spendEntry(1, '-2.0000')], 1));
    $client = spendClientAfter(['commerce.ledger.read' => ['scenario' => 'unavailable']]);
    expect(fn () => aiSpendReport($client))->toThrow(CapabilityUnavailable::class);
});

it('refuses cursor repetition snapshot changes and an exhausted bounded read', function (): void {
    $first = spendPage([spendEntry(1, '-2.0000')], 1);
    $this->double->plan($first);
    expect(fn () => aiSpendReport())->toThrow(CapabilityUnavailable::class);
    $this->double->plan($first);
    expect(fn () => aiSpendReport(spendClientAfter(spendPage([spendEntry(2, '-3.0000')], through: 4))))->toThrow(CapabilityUnavailable::class, 'snapshot_changed');
    $this->double->plan($first);
    $bounded = new HttpBillingClient(new WireClient($this->catalog, $this->double->endpoint()), $this->tenant, 1);
    expect(fn () => aiSpendReport($bounded))->toThrow(CapabilityUnavailable::class, 'page_budget_exhausted');
});

it('refuses wrong account time window and malformed owner amounts', function (): void {
    foreach (['account_id' => (string) Str::uuid7(), 'created_at' => '2026-10-15T12:00:00Z', 'delta' => 'not-numeric'] as $field => $value) {
        $row = spendEntry(1, '-2.0000');
        $row[$field] = $value;
        $this->double->plan(spendPage([$row]));
        expect(fn () => aiSpendReport())->toThrow(CapabilityUnavailable::class);
    }
});

it('requires a school and valid account before reading and requires school on the console', function (): void {
    expect(fn () => $this->tenant->runFor(TenantKey::platform(), fn () => (new CreditSpendReport($this->client))->execute($this->account, new DateTimeImmutable, new DateTimeImmutable)))
        ->toThrow(InvalidArgumentException::class, 'explicit school');
    expect(fn () => $this->tenant->runFor(TenantKey::platform(), fn () => iterator_to_array($this->client->entriesFor($this->account))))->toThrow(CapabilityUnavailable::class);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => iterator_to_array($this->client->entriesFor('invalid-account'))))
        ->toThrow(CapabilityUnavailable::class);
    expect($this->tenant->runFor(TenantKey::platform(), fn () => Artisan::call('ai:credits:spend-report', ['accountId' => $this->account])))->toBe(1);
});

it('runs the console report in its explicit school using the configured wire binding', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_COMMERCE_URL='.$endpoint->baseUrl);
    putenv('AI_COMMERCE_CREDENTIAL='.substr($endpoint->authorization(), 7));
    $this->double->plan(spendPage([spendEntry(1, '-2.0000')]));
    $exit = $this->tenant->runFor(TenantKey::platform(), fn () => Artisan::call('ai:credits:spend-report', [
        'accountId' => $this->account, '--school' => $this->school, '--from' => '2026-10-16T00:00:00Z', '--to' => '2026-10-16T23:59:59Z',
    ]));
    expect($exit)->toBe(0)->and(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['total_consume'])->toBe('2.0000');
});

it('selects the actual configured adapter and names missing wire configuration', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_COMMERCE_URL='.$endpoint->baseUrl);
    putenv('AI_COMMERCE_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(CreditLedgerQuery::class))->toBeInstanceOf(HttpBillingClient::class);
    putenv('AI_COMMERCE_URL');
    putenv('AI_COMMERCE_CREDENTIAL');
    expect(app(CreditLedgerQuery::class))->toBeInstanceOf(CommerceCreditLedgerQuery::class)
        ->and(fn () => app(CreditLedgerQuery::class)->entriesFor($this->account))->toThrow(CapabilityUnavailable::class, 'wire_not_configured');
});
