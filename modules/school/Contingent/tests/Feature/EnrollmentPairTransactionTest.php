<?php

declare(strict_types=1);

use Contingent\Application\Enrollment\EnrollmentWriter;
use Contingent\Application\Ports\Identity\AccountReader;
use Contingent\Domain\Fsm\Guards\CanActivateEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\SchoolClassReader;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('refuses guard and writer pair locks outside a transaction before any advisory lock', function (): void {
    $school = (string) Str::uuid7();
    $student = (string) Str::uuid7();
    $accounts = Mockery::mock(AccountReader::class);
    $accounts->shouldReceive('exists')->once()->with($student)->andReturnTrue();
    $guard = new CanActivateEnrollment($accounts, Mockery::mock(SchoolClassReader::class), app(TenantContext::class));
    DB::connection()->enableQueryLog();
    DB::connection()->flushQueryLog();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($guard, $school, $student): void {
        expect(DB::transactionLevel())->toBe(0);
        expect(fn () => $guard->check([
            'school_id' => $school, 'student_id' => $student, 'education_form' => 'family',
            'enrolled_at' => now()->toDateString(), 'class_id' => null,
        ]))->toThrow(LogicException::class, 'Enrollment pair lock requires an open transaction.');
        $lock = new ReflectionMethod(EnrollmentWriter::class, 'lockPair');
        expect(fn () => $lock->invoke(app(EnrollmentWriter::class), $student, $school))
            ->toThrow(LogicException::class, 'Enrollment pair lock requires an open transaction.');
    });
    expect(array_filter(DB::connection()->getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'pg_advisory_xact_lock')))->toBe([]);
    DB::connection()->disableQueryLog();
});
