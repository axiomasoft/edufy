<?php

declare(strict_types=1);

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Domain\Enums\EntitlementFeature;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\WebhookStatus;
use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Entitlement;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Domain\Models\PaymentWebhook;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Infrastructure\Tenancy\Inv07TenancyAllowlist;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

it('creates the seven billing wave tables with their database constraints', function (): void {
    foreach ([
        'bil_credit_accounts',
        'bil_credit_entries',
        'bil_invoices',
        'bil_payments',
        'bil_entitlements',
        'bil_balance_checkpoints',
        'bil_payment_webhooks',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'bil_credit_entries_entry_type_domain',
            'bil_credit_entries_delta_nonzero',
            'bil_invoices_status_domain',
            'bil_invoices_currency_rub',
            'bil_payments_provider_domain',
            'bil_payments_status_domain',
            'bil_payments_currency_rub',
            'bil_payments_external_id_provider',
            'bil_payment_webhooks_status_domain',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(9);
    expect(DB::selectOne("SELECT 1 FROM pg_indexes WHERE indexname = 'bil_payments_provider_external_uniq'"))->not->toBeNull();
});

it('rolls back and reapplies the Billing migration path', function (): void {
    $aiTasksCreditFkPath = 'modules/ai/AiCore/database/migrations/2026_09_18_090700_add_credit_fks_to_ai_tasks_table.php';
    $marketplacePaymentFkPath = 'modules/commerce/Marketplace/database/migrations/2026_09_21_150070_add_payment_fk_to_mkt_purchases.php';
    $path = 'modules/commerce/Billing/database/migrations';

    expect(Artisan::call('migrate:rollback', ['--path' => $aiTasksCreditFkPath, '--force' => true]))->toBe(0);
    expect(Artisan::call('migrate:rollback', ['--path' => $marketplacePaymentFkPath, '--force' => true]))->toBe(0);
    expect(Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]))->toBe(0);
    expect(Schema::hasTable('bil_credit_accounts'))->toBeFalse();

    expect(Artisan::call('migrate', ['--path' => $path, '--force' => true]))->toBe(0);
    expect(Artisan::call('migrate', ['--path' => $marketplacePaymentFkPath, '--force' => true]))->toBe(0);
    expect(Artisan::call('migrate', ['--path' => $aiTasksCreditFkPath, '--force' => true]))->toBe(0);
    expect(Schema::hasTable('bil_credit_accounts'))->toBeTrue();
});

it('rejects duplicate consume references through the partial unique index', function (): void {
    $tenant = app(TenantContext::class);
    $referenceId = (string) Str::uuid7();

    $tenant->runFor(TenantKey::platform(), function () use ($referenceId): void {
        $account = CreditAccount::factory()->create([
            'holder_type' => (new School)->getMorphClass(),
            'holder_id' => School::factory()->create()->id,
        ]);

        CreditEntry::factory()->forAccount($account)->consume('ai_tasks', $referenceId)->create();

        expect(fn () => CreditEntry::factory()->forAccount($account)->nextSeqFor($account)->consume('ai_tasks', $referenceId)->create())
            ->toThrow(UniqueConstraintViolationException::class);
    });
});

it('rejects duplicate plan_grant rows for the same account period key', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        $account = CreditAccount::factory()->create([
            'holder_type' => (new School)->getMorphClass(),
            'holder_id' => School::factory()->create()->id,
        ]);

        CreditEntry::factory()->forAccount($account)->planGrant('2026-09')->create();

        expect(fn () => CreditEntry::factory()->forAccount($account)->nextSeqFor($account)->planGrant('2026-09')->create())
            ->toThrow(UniqueConstraintViolationException::class);
    });
});

it('rejects ledger rows with invalid entry types through the CHECK domain', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        $account = CreditAccount::factory()->create([
            'holder_type' => (new School)->getMorphClass(),
            'holder_id' => School::factory()->create()->id,
        ]);

        expect(fn () => DB::table('bil_credit_entries')->insert([
            'id' => (string) Str::uuid7(),
            'account_id' => $account->id,
            'seq' => 1,
            'delta' => '1.0000',
            'balance_after' => '1.0000',
            'entry_type' => 'invalid',
            'created_at' => now('UTC'),
        ]))->toThrow(QueryException::class);
    });
});

it('rejects non-RUB invoice currency through the CHECK domain', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        expect(fn () => DB::table('bil_invoices')->insert([
            'id' => (string) Str::uuid7(),
            'customer_type' => (new School)->getMorphClass(),
            'customer_id' => School::factory()->create()->id,
            'number' => '2026-000001',
            'status' => 'draft',
            'currency' => 'USD',
            'amount' => '100.00',
            'items' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]))->toThrow(QueryException::class);
    });
});

it('generates invoice numbers from the PostgreSQL sequence', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        $school = School::factory()->create();
        $first = Invoice::factory()->create([
            'customer_type' => (new School)->getMorphClass(),
            'customer_id' => $school->id,
        ]);
        $second = Invoice::factory()->create([
            'customer_type' => (new School)->getMorphClass(),
            'customer_id' => $school->id,
        ]);

        $first->refresh();
        $second->refresh();

        expect($first->number)->toMatch('/^\d{4}-\d{6}$/');
        expect($second->number)->toMatch('/^\d{4}-\d{6}$/');
        expect($first->number)->not->toBe($second->number);
    });
});

it('rejects duplicate payment provider external ids through the partial unique index', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        Payment::factory()->create([
            'provider' => PaymentProvider::Yookassa->value,
            'external_id' => 'evt-duplicate',
        ]);

        expect(fn () => Payment::factory()->create([
            'provider' => PaymentProvider::Yookassa->value,
            'external_id' => 'evt-duplicate',
        ]))->toThrow(UniqueConstraintViolationException::class);
    });
});

it('accepts retryable webhook status and retry columns on the inbox', function (): void {
    $tenant = app(TenantContext::class);

    expect(Schema::hasColumns('bil_payment_webhooks', ['attempt_count', 'next_retry_at', 'last_error']))->toBeTrue();

    $tenant->runFor(TenantKey::platform(), function (): void {
        $webhook = PaymentWebhook::factory()->create([
            'status' => WebhookStatus::Retryable->value,
            'attempt_count' => 2,
        ]);

        expect($webhook->fresh()->status)->toBe(WebhookStatus::Retryable)
            ->and($webhook->fresh()->attempt_count)->toBe(2);
    });
});

it('rejects duplicate payment webhook deliveries through the unique inbox key', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        PaymentWebhook::factory()->create([
            'provider' => PaymentProvider::Yookassa->value,
            'external_event_id' => 'evt-1',
        ]);

        expect(fn () => PaymentWebhook::factory()->create([
            'provider' => PaymentProvider::Yookassa->value,
            'external_event_id' => 'evt-1',
        ]))->toThrow(UniqueConstraintViolationException::class);
    });
});

it('rejects a second entitlement for the same account feature code', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        $account = CreditAccount::factory()->create([
            'holder_type' => (new School)->getMorphClass(),
            'holder_id' => School::factory()->create()->id,
        ]);

        Entitlement::factory()->create([
            'account_id' => $account->id,
            'feature_code' => EntitlementFeature::AiCredits->value,
        ]);

        expect(fn () => Entitlement::factory()->create([
            'account_id' => $account->id,
            'feature_code' => EntitlementFeature::AiCredits->value,
        ]))->toThrow(UniqueConstraintViolationException::class);
    });
});

it('keeps only the account foreign key on ai_tasks and the canonical consume reference in the ledger', function (): void {
    expect(Schema::hasColumn('ai_tasks', 'credit_entry_id'))->toBeFalse();

    $foreignKeys = collect(DB::select(<<<'SQL'
        SELECT conname, confdeltype::text AS delete_action
        FROM pg_constraint
        WHERE conrelid = 'ai_tasks'::regclass
          AND contype = 'f'
          AND conname IN ('ai_tasks_credit_account_id_foreign', 'ai_tasks_credit_entry_id_foreign')
        SQL));

    expect($foreignKeys->pluck('conname')->all())
        ->toBe(['ai_tasks_credit_account_id_foreign']);
    expect($foreignKeys->pluck('delete_action')->unique()->all())->toBe(['r']);
});

it('marks all seven billing roots for the explicit platform visibility exception', function (): void {
    foreach ([
        CreditAccount::class,
        CreditEntry::class,
        Invoice::class,
        Payment::class,
        Entitlement::class,
        BalanceCheckpoint::class,
        PaymentWebhook::class,
    ] as $model) {
        expect((new $model)->allowsPlatformSchoolRows())->toBeTrue();
    }
});

it('registers exactly seven new Inv07 allowlist rows for billing carriers', function (): void {
    $allowlist = Inv07TenancyAllowlist::entries();

    foreach ([
        'bil_credit_accounts',
        'bil_credit_entries',
        'bil_invoices',
        'bil_payments',
        'bil_entitlements',
        'bil_balance_checkpoints',
        'bil_payment_webhooks',
    ] as $table) {
        expect($allowlist)->toHaveKey($table);
        expect($allowlist[$table])->not->toBeEmpty();
        expect(Schema::hasColumn($table, 'school_id'))->toBeFalse();
    }
});

it('seeds billing settings keys idempotently and resolves them through SettingsPort', function (): void {
    $billingKeys = collect(SetDefinitionsSeeder::definitions())
        ->filter(fn (array $definition): bool => str_starts_with($definition['key'], 'billing.'))
        ->pluck('key')
        ->values()
        ->all();

    expect($billingKeys)->toHaveCount(11)
        ->and($billingKeys)->toContain('billing.reservation_ttl_minutes', 'billing.checkpoint_cadence_hours');

    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $firstCount = DB::table('set_definitions')->where('category', 'billing')->count();
    $this->seed(SetDefinitionsSeeder::class);

    expect($firstCount)->toBe(11);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($billingKeys): void {
        $settings = app(SettingsPort::class);

        foreach ($billingKeys as $key) {
            expect($settings->resolve(key: $key))->not->toBeNull();
        }
    });
});
