<?php

declare(strict_types=1);

use Contingent\Application\Ports\Platform\SettingsPort;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\CanonicalAccount;

it('rejects a malformed expiry school before resolving settings or running transitions', function (): void {
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldNotReceive('resolve');
    $machines = Mockery::mock(StateMachinePort::class);
    $machines->shouldNotReceive('fire');
    app()->instance(SettingsPort::class, $settings);
    app()->instance(StateMachinePort::class, $machines);

    expect(Artisan::call('contingent:expire-prescreen-holds', ['schoolId' => 'malformed']))->toBe(Command::INVALID);
});

it('expires every hold across a changing page without processing another school', function (): void {
    $school = School::factory()->create()->id;
    $other = School::factory()->create()->id;
    $tenant = app(TenantContext::class);
    $make = function (string $school, int $count) use ($tenant): void {
        $tenant->runFor(new TenantKey('school', $school), function () use ($school, $count): void {
            for ($i = 0; $i < $count; $i++) {
                $staff = SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => CanonicalAccount::factory()->create()->id]);
                StaffVerification::factory()->create([
                    'school_id' => $school, 'school_staff_id' => $staff->id, 'status' => 'prescreen_hold',
                    'case_id' => 'held-case-'.$i, 'updated_at' => now()->subMinutes(61 + $i),
                ]);
            }
        });
    };
    $make($school, 101);
    $make($other, 1);
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->once()->with('ai.vetting_prescreen_hold_timeout_minutes', ['school' => $school])->andReturn(60);
    app()->instance(SettingsPort::class, $settings);
    expect(Artisan::call('contingent:expire-prescreen-holds', ['schoolId' => $school]))->toBe(Command::SUCCESS)
        ->and($tenant->runFor(new TenantKey('school', $school), fn (): int => StaffVerification::query()->where('status', 'prescreen_hold')->count()))->toBe(0)
        ->and($tenant->runFor(new TenantKey('school', $school), fn (): int => StaffVerification::query()->where('status', 'in_review')->count()))->toBe(101)
        ->and($tenant->runFor(new TenantKey('school', $other), fn (): int => StaffVerification::query()->where('status', 'prescreen_hold')->count()))->toBe(1);
});
