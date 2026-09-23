<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use Billing\Application\Gate\ReserveCredits;
use Billing\Contracts\CreditGateSubject;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Support\Facades\DB;
use Notifications\Contracts\NotificationCategory;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Ledger/support.php';

function seedBillingGate(): void
{
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);

    app(TenantContext::class)->runPlatform(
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

function gateSchoolAccount(School $school, string $balance = '75.0000'): CreditAccount
{
    return app(TenantContext::class)->runPlatform(function () use ($school, $balance): CreditAccount {
        return CreditAccount::factory()->create([
            'holder_type' => $school->getMorphClass(),
            'holder_id' => $school->id,
            'balance' => $balance,
        ]);
    });
}

function gateSubjectForSchool(School $school): CreditGateSubject
{
    return new CreditGateSubject(schoolId: $school->id);
}

function gateReserveInTransaction(CreditGateSubject $subject, string $agentCode, string $estimate): mixed
{
    return app(TenantContext::class)->runPlatform(
        fn () => DB::transaction(
            fn () => app(ReserveCredits::class)->execute(subject: $subject, agentCode: $agentCode, estimate: $estimate),
        ),
    );
}

function gateSetReservationTtlMinutes(int $minutes): void
{
    app(TenantContext::class)->runPlatform(
        fn () => app(SettingsPort::class)->put(
            key: 'billing.reservation_ttl_minutes',
            level: 'platform',
            scopeId: null,
            value: $minutes,
        ),
    );
}

function gateSetOverdraftBuffer(string $amount, School $school): void
{
    app(TenantContext::class)->runForSchool(
        schoolId: $school->id,
        operation: fn () => app(SettingsPort::class)->put(
            key: 'billing.overdraft_buffer_credits',
            level: 'school',
            scopeId: $school->id,
            value: $amount,
        ),
    );
}
