<?php

declare(strict_types=1);

use Billing\Application\Topup\RunAutoTopup;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Payment;
use Billing\Tests\Support\BillingPolicy;
use Billing\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support.php';

uses(ServiceTestCase::class, CommittedDatabase::class);

it('holds the account lock through automatic purchase and a second trigger has no second effect', function (): void {
    seedBillingLedger();
    paymentsSetPaymentDriver('manual');
    $school = SchoolRef::create();
    BillingPolicy::forSchool($school->id);
    $account = paymentsSchoolAccount($school, '5.0000', [
        'enabled' => true, 'threshold' => '10.0000', 'package_credits' => '100.0000', 'package_amount' => '500.00', 'provider' => 'manual',
    ]);
    $connection = DB::connection();
    config(['database.connections.auto_topup_probe' => $connection->getConfig()]);
    $checked = false;
    DB::listen(function ($query) use ($account, $connection, &$checked): void {
        if ($checked || $query->connection !== $connection || ! str_contains($query->sql, 'bil_credit_accounts') || ! str_contains(strtolower($query->sql), 'for update')) {
            return;
        }
        $checked = true;
        expect($connection->transactionLevel())->toBeGreaterThan(0);
        try {
            DB::connection('auto_topup_probe')->select('SELECT id FROM bil_credit_accounts WHERE id = ? FOR UPDATE NOWAIT', [$account->id]);
            test()->fail('A competing PostgreSQL connection acquired the automatic top-up account.');
        } catch (QueryException $error) {
            expect($error->errorInfo[0] ?? null)->toBe('55P03');
        }
    });
    try {
        $payment = app(RunAutoTopup::class)->execute($account->id);
        expect($checked)->toBeTrue()->and($payment)->toBeString()
            ->and(app(RunAutoTopup::class)->execute($account->id))->toBeNull();
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
            expect(Payment::query()->count())->toBe(1)->and(CreditEntry::query()->count())->toBe(1)
                ->and((string) $account->refresh()->balance)->toBe('105.0000');
        });
    } finally {
        DB::purge('auto_topup_probe');
        app(TenantContext::class)->clear();
    }
});
