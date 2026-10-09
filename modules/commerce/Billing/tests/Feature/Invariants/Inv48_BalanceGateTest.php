<?php

declare(strict_types=1);

use Billing\Infrastructure\Gate\SlotReservationRepository;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Gate/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingGate();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 48', function (): void {
    it('detector contract: aggregate explain plan uses the canonical ai_tasks carrier', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '10.0000');

        $plan = billingRunDetector(
            fn () => app(SlotReservationRepository::class)->explainAggregatePlan(
                accountId: $account->id,
                ttlMinutes: 60,
            ),
        );

        assert(is_string($plan));
        expect($plan)->toContain('ai_tasks');
    });

    it('serializes parallel reserves so balance 10 and estimate 8 allow only one slot', function (): void {
        $school = School::factory()->create();
        $account = gateSchoolAccount(school: $school, balance: '10.0000');
        $subject = gateSubjectForSchool(school: $school);
        $created = 0;

        foreach (range(1, 5) as $attempt) {
            $decision = gateReserveInTransaction(
                subject: $subject,
                agentCode: 'recommendations',
                estimate: '8.0000',
            );

            if ($decision->isReserved()) {
                $created++;
                DB::table('ai_task_slots')->insert([
                    'task_id' => gatePersistTask(accountId: $account->id, schoolId: $school->id, estimate: '8.0000'),
                    'agent_code' => 'recommendations',
                    'subject_type' => 'lsn_lessons',
                    'subject_id' => (string) Str::uuid7(),
                    'credit_account_id' => $account->id,
                    'estimate' => '8.0000',
                    'started_at' => now(),
                    'contour' => 'confirmable',
                ]);
            }
        }

        expect($created)->toBe(1);
    });
});
