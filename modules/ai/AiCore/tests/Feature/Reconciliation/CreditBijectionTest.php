<?php

declare(strict_types=1);

use AiCore\Application\Reconciliation\ReconcileCreditBijection;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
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
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;

uses(RefreshDatabase::class)->group('AiCoreReconciliation');

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->seed(AiAgentsSeeder::class);
    $this->tenant = app(TenantContext::class);
    $this->school = SchoolRef::create()->id;
    $this->account = (string) Str::uuid7();
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'commerce', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-audit-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->requests = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->requests));
    $this->client = new HttpBillingClient(new WireClient($catalog, $this->double->endpoint(), http: new Client(['handler' => $stack])), $this->tenant);
    $this->commerceEnv = ['AI_COMMERCE_URL' => getenv('AI_COMMERCE_URL'), 'AI_COMMERCE_CREDENTIAL' => getenv('AI_COMMERCE_CREDENTIAL')];
});

afterEach(function (): void {
    $this->double->stop();
    $this->tenant->clear();
    foreach ($this->commerceEnv as $name => $value) {
        putenv($value === false ? $name : $name.'='.$value);
    }
});

function auditTask(array $overrides = [], ?string $school = null): AiTask
{
    $school ??= test()->school;

    return test()->tenant->runFor(new TenantKey('school', $school), function () use ($school, $overrides): AiTask {
        $agent = AiAgent::query()->where('code', 'homework_check')->firstOrFail();

        return AiTask::factory()->create(array_replace([
            'school_id' => $school, 'agent_id' => $agent->id, 'agent_code' => $agent->code,
            'status' => AiTaskStatus::Completed, 'credits_cost' => '3.5000',
            'credit_account_id' => test()->account, 'finished_at' => now()->subMinutes(10),
        ], $overrides));
    });
}

function auditEntry(int $seq, string $taskId, string $referenceType = 'ai_task'): array
{
    return ['id' => (string) Str::uuid7(), 'account_id' => test()->account, 'prev_entry_id' => null, 'seq' => $seq,
        'delta' => '-3.5000', 'balance_after' => '96.5000', 'entry_type' => 'consume', 'created_at' => now()->toIso8601String(),
        'reference_type' => $referenceType === 'ai_task' ? (new AiTask)->getMorphClass() : $referenceType, 'reference_id' => $taskId];
}

function auditPage(array $entries, ?int $next = null): array
{
    return ['commerce.ledger.read' => ['scenario' => 'success', 'data' => ['result' => [
        'entries' => $entries, 'through_seq' => 10, 'next_after_seq' => $next,
        'consume_entry_id' => null, 'school_holder_id' => test()->school,
    ]]]];
}

function creditAudit(?HttpBillingClient $client = null): array
{
    return test()->tenant->runFor(new TenantKey('school', test()->school),
        fn (): array => (new ReconcileCreditBijection(query: $client ?? test()->client))->execute(accountId: test()->account));
}

it('reports a missing legacy consume repeatedly without backfill money events or task mutation', function (): void {
    $this->double->plan(auditPage([]));
    $clean = creditAudit();
    expect($clean['counts'])->toBe(['missing_consume' => 0, 'unmatched_consume' => 0, 'durable_consumes' => 0])
        ->and($clean['findings'])->toBe([])->and($clean['operator_required'])->toBeFalse();
    $task = auditTask();
    $before = $this->tenant->runFor(new TenantKey('school', $this->school),
        fn (): array => AiTask::query()->findOrFail($task->id)->getRawOriginal());
    $first = creditAudit();
    $second = creditAudit();
    expect($first['mode'])->toBe('audit_only')->and($first['repairs'])->toBe(0)
        ->and($first['operator_required'])->toBeTrue()->and($first['counts']['missing_consume'])->toBe(1)
        ->and($first['findings'])->toBe([['kind' => 'missing_consume', 'entry_id' => null, 'task_id' => $task->id]])
        ->and($second['findings'])->toBe($first['findings']);
    $this->tenant->runFor(new TenantKey('school', $this->school), function () use ($task, $before): void {
        expect(AiTask::query()->findOrFail($task->id)->getRawOriginal())->toBe($before)
            ->and(DB::table('carrier_outbox')->where('name', 'aicore.credit.bijection_repair')->count())->toBe(0);
    });
    expect($this->requests)->toHaveCount(3);
    foreach ($this->requests as $request) {
        expect($request['request']->getUri()->getPath())->toBe('/internal/v1/ledger/read');
    }
});

it('reports orphan and non-completed legacy consumes for an operator without adjustment', function (AiTaskStatus $status): void {
    $task = auditTask(['status' => $status, 'finished_at' => $status === AiTaskStatus::Running ? null : now()]);
    $orphan = auditEntry(1, (string) Str::uuid7());
    $incomplete = auditEntry(2, $task->id);
    $this->double->plan(auditPage([$orphan, $incomplete]));
    $result = creditAudit();
    expect($result['counts'])->toBe(['missing_consume' => 0, 'unmatched_consume' => 2, 'durable_consumes' => 0])
        ->and($result['findings'])->toBe([
            ['kind' => 'unmatched_consume', 'entry_id' => $orphan['id'], 'task_id' => $orphan['reference_id']],
            ['kind' => 'unmatched_consume', 'entry_id' => $incomplete['id'], 'task_id' => $task->id],
        ])
        ->and($result['repairs'])->toBe(0)->and($this->requests)->toHaveCount(1);
})->with([AiTaskStatus::Running, AiTaskStatus::Failed, AiTaskStatus::Cancelled, AiTaskStatus::Rejected]);

it('excludes durable markers even after capture confirmation before local finalization or with no surviving task', function (): void {
    $reservation = (string) Str::uuid7();
    $task = auditTask(['status' => AiTaskStatus::Running, 'reservation_id' => $reservation, 'finished_at' => null]);
    $missingTask = (string) Str::uuid7();
    $executionOnly = auditTask();
    $this->tenant->runFor(new TenantKey('school', $this->school), function () use ($task, $missingTask, $reservation, $executionOnly): void {
        foreach ([$task->id, $missingTask] as $taskId) {
            AiRunIntent::query()->create(['operation_id' => (string) Str::uuid7(), 'school_id' => $this->school, 'task_id' => $taskId,
                'agent_code' => 'homework_check', 'account_ref' => $this->account, 'amount_minor' => 35000, 'state' => 'captured',
                'reservation_id' => $taskId === $task->id ? $reservation : (string) Str::uuid7(),
                'settlement_action' => 'capture', 'settlement_operation_id' => (string) Str::uuid7(), 'settlement_outcome' => 'confirmed']);
        }
        AiRunExecution::query()->create(['school_id' => $this->school, 'task_id' => $executionOnly->id,
            'agent_code' => 'homework_check', 'prompt' => 'private', 'state' => 'uncertain']);
    });
    $this->double->plan(auditPage([auditEntry(1, $reservation, 'bil_reservation'), auditEntry(2, $task->id), auditEntry(3, $missingTask)]));
    $result = creditAudit();
    expect($result['counts'])->toBe(['missing_consume' => 0, 'unmatched_consume' => 0, 'durable_consumes' => 3])
        ->and($result['findings'])->toBe([])->and($result['operator_required'])->toBeFalse();
    $this->tenant->runFor(new TenantKey('school', $this->school), function (): void {
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->where('settlement_outcome', 'confirmed')->count())->toBe(2)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->where('state', 'uncertain')->count())->toBe(1);
    });
});

it('limits missing-consume observations to old completed tasks in the named school and account', function (): void {
    $matched = auditTask();
    auditTask(['finished_at' => now()]);
    auditTask(['credit_account_id' => (string) Str::uuid7()]);
    auditTask(school: SchoolRef::create()->id);
    auditTask(['status' => AiTaskStatus::Running, 'finished_at' => null]);
    $this->double->plan(auditPage([auditEntry(1, $matched->id)]));
    $result = creditAudit();
    expect($result['counts'])->toBe(['missing_consume' => 0, 'unmatched_consume' => 0, 'durable_consumes' => 0])
        ->and($result['school_id'])->toBe($this->school)->and($result['account_id'])->toBe($this->account);
});

it('does not resolve another schools task as a matching legacy consume', function (): void {
    $foreign = auditTask(school: SchoolRef::create()->id);
    $this->double->plan(auditPage([auditEntry(1, $foreign->id)]));
    expect(creditAudit()['counts']['unmatched_consume'])->toBe(1);
});

it('consumes all owner pages and refuses a later outage without returning a partial audit', function (): void {
    $task = auditTask();
    $this->double->plan(auditPage([auditEntry(1, $task->id)], 1));
    $stack = HandlerStack::create();
    $stack->push(Middleware::mapResponse(function (ResponseInterface $reply): ResponseInterface {
        $this->double->plan(['commerce.ledger.read' => ['scenario' => 'unavailable']]);

        return $reply;
    }));
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $client = new HttpBillingClient(new WireClient($catalog, $this->double->endpoint(), http: new Client(['handler' => $stack])), $this->tenant);
    expect(fn () => creditAudit($client))->toThrow(CapabilityUnavailable::class);
    $this->double->plan(auditPage([auditEntry(1, $task->id)], 1));
    $stack = HandlerStack::create();
    $stack->push(Middleware::mapResponse(function (ResponseInterface $reply): ResponseInterface {
        $this->double->plan(auditPage([auditEntry(2, (string) Str::uuid7())]));

        return $reply;
    }));
    $client = new HttpBillingClient(new WireClient($catalog, $this->double->endpoint(), http: new Client(['handler' => $stack])), $this->tenant);
    expect(creditAudit($client)['counts'])->toBe(['missing_consume' => 0, 'unmatched_consume' => 1, 'durable_consumes' => 0]);
});

it('requires an explicit school and account and retires the global scheduled repair', function (): void {
    expect(fn () => $this->tenant->runFor(TenantKey::platform(), fn () => (new ReconcileCreditBijection(query: $this->client))->execute($this->account)))
        ->toThrow(InvalidArgumentException::class, 'explicit school');
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => (new ReconcileCreditBijection(query: $this->client))->execute('invalid')))
        ->toThrow(InvalidArgumentException::class);
    expect($this->requests)->toBe([]);
    expect($this->tenant->runFor(TenantKey::platform(), fn () => Artisan::call('ai:reconcile:credits', ['accountId' => $this->account])))->toBe(1);
    $commands = array_map(static fn ($event): ?string => $event->command, app(Schedule::class)->events());
    expect($commands)->not->toBe([])->and(implode(' ', array_filter($commands)))->not->toContain('ai:reconcile:credits');
});

it('runs the explicit console audit using the configured read-only Commerce boundary', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_COMMERCE_URL='.$endpoint->baseUrl);
    putenv('AI_COMMERCE_CREDENTIAL='.substr($endpoint->authorization(), 7));
    $this->double->plan(auditPage([]));
    $exit = $this->tenant->runFor(TenantKey::platform(), fn () => Artisan::call('ai:reconcile:credits', ['accountId' => $this->account, '--school' => $this->school]));
    $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($exit)->toBe(0)->and($result['mode'])->toBe('audit_only')->and($result['repairs'])->toBe(0)
        ->and($result['account_id'])->toBe($this->account)->and($result['school_id'])->toBe($this->school)
        ->and($this->tenant->isPlatform())->toBeFalse();
});
