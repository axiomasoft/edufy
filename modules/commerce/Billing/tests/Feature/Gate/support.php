<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Models\AiTask;
use Billing\Application\Gate\ReserveCredits;
use Billing\Application\Ports\Notifications\NotificationCategory;
use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Contracts\CreditGateSubject;
use Billing\Domain\Models\CreditAccount;
use Billing\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Ledger/support.php';

function seedBillingGate(): void
{
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);

    app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(SettingsPort::class)->put(
            key: 'ntf.channel_allowlist',
            level: 'platform',
            scopeId: null,
            value: array_fill_keys(
                array_map(fn (NotificationCategory $category): string => $category->value, NotificationCategory::cases()),
                ['inapp'],
            ),
        ),
    );
}

function gateSchoolAccount(SchoolRef $school, string $balance = '75.0000'): CreditAccount
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($school, $balance): CreditAccount {
        return CreditAccount::factory()->create([
            'holder_type' => $school->getMorphClass(),
            'holder_id' => $school->id,
            'balance' => $balance,
        ]);
    });
}

function gateSubjectForSchool(SchoolRef $school): CreditGateSubject
{
    return new CreditGateSubject(schoolId: $school->id);
}

function gateReserveInTransaction(CreditGateSubject $subject, string $agentCode, string $estimate): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => DB::transaction(
            fn () => app(ReserveCredits::class)->execute(subject: $subject, agentCode: $agentCode, estimate: $estimate),
        ),
    );
}

function gateSetReservationTtlMinutes(int $minutes): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(SettingsPort::class)->put(
            key: 'billing.reservation_ttl_minutes',
            level: 'platform',
            scopeId: null,
            value: $minutes,
        ),
    );
}

function gateSetOverdraftBuffer(string $amount, SchoolRef $school): void
{
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn () => app(SettingsPort::class)->put(
        key: 'billing.overdraft_buffer_credits',
        level: 'school',
        scopeId: $school->id,
        value: $amount,
    ));
}

/** A successful admission fixture must persist its task, as the real create operation does in the same transaction. */
function gatePersistTask(string $accountId, string $schoolId, string $estimate): string
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), fn (): string => AiTask::factory()->create([
        'school_id' => $schoolId, 'credit_account_id' => $accountId,
        'agent_id' => DB::table('ai_agents')->value('id'), 'agent_code' => 'recommendations',
        'estimate' => $estimate, 'credits_cost' => $estimate, 'status' => 'queued',
    ])->id);
}
