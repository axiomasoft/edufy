<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->seed(AiAgentsSeeder::class);
    $this->school = SchoolRef::create()->id;
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function runOperationMigration(): Migration
{
    $module = dirname((new ReflectionClass(AiTask::class))->getFileName(), 4);

    return require $module.'/database/migrations/2026_10_16_150000_bind_native_run_operations.php';
}

function runOperationTask(array $attributes = []): AiTask
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school), fn () => AiTask::factory()->create($attributes + [
        'agent_id' => AiAgent::query()->where('code', 'tutor')->sole()->id, 'agent_code' => 'tutor', 'school_id' => test()->school,
    ]));
}

it('round trips an unused binding schema and retains legacy tasks with null operation identity', function (): void {
    $legacy = runOperationTask();
    $migration = runOperationMigration();
    $migration->down();
    expect(Schema::hasColumn('ai_tasks', 'operation_id'))->toBeFalse();
    $migration->up();
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($legacy): void {
        $saved = $legacy->refresh();
        expect(Schema::hasColumns('ai_tasks', ['operation_id', 'request_hash']))->toBeTrue()
            ->and($saved->operation_id)->toBeNull()->and($saved->request_hash)->toBeNull()->and($saved->status->value)->toBe('queued');
    });
});

it('refuses rollback before losing any used task operation reference', function (): void {
    $operation = (string) Str::uuid7();
    $task = runOperationTask(['operation_id' => $operation, 'request_hash' => str_repeat('a', 64)]);
    try {
        runOperationMigration()->down();
        $this->fail('Used operation identity was discarded.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0] ?? null)->toBe('23514');
    }
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($task, $operation): void {
        expect($task->refresh()->operation_id)->toBe($operation)->and($task->request_hash)->toBe(str_repeat('a', 64))
            ->and(Schema::hasColumns('ai_tasks', ['operation_id', 'request_hash']))->toBeTrue();
    });
});

it('requires paired operation fields and a complete lowercase fingerprint', function (string $invalid): void {
    $attributes = match ($invalid) {
        'operation_only' => ['operation_id' => (string) Str::uuid7()],
        'hash_only' => ['request_hash' => str_repeat('a', 64)],
        'short_hash' => ['operation_id' => (string) Str::uuid7(), 'request_hash' => 'short'],
    };
    try {
        DB::transaction(fn () => runOperationTask($attributes));
        $this->fail('Invalid operation pair was accepted.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0] ?? null)->toBe('23514');
    }
})->with(['operation_only', 'hash_only', 'short_hash']);

it('enforces one immutable operation binding across tasks', function (): void {
    $operation = (string) Str::uuid7();
    $task = runOperationTask(['operation_id' => $operation, 'request_hash' => str_repeat('b', 64)]);
    OwnerRuntimeFixture::connect();
    expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('ai_runtime');
    try {
        DB::transaction(fn () => runOperationTask(['operation_id' => $operation, 'request_hash' => str_repeat('c', 64)]));
        $this->fail('Two tasks share one operation.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0] ?? null)->toBe('23505');
    }
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($task, $operation): void {
        foreach (['operation_id' => (string) Str::uuid7(), 'request_hash' => str_repeat('c', 64)] as $field => $value) {
            try {
                // The normal application writer already refuses unnamed task updates. Exercise the additional
                // physical constraint through the same guarded run PDO, without changing either guard or grants.
                DB::transaction(function () use ($task, $field, $value): void {
                    $statement = DB::connection()->getPdo()->prepare('UPDATE ai_tasks SET '.$field.' = ? WHERE id = ? AND school_id = ?');
                    $statement->execute([$value, $task->id, $this->school]);
                });
                $this->fail('A task operation was rebound.');
            } catch (PDOException $error) {
                expect($error->errorInfo[0] ?? null)->toBe('23514')->and($error->getMessage())->toContain('identity is immutable');
            }
        }
        expect($task->refresh()->operation_id)->toBe($operation)->and($task->request_hash)->toBe(str_repeat('b', 64));
    });
});
