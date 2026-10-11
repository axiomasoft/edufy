<?php

declare(strict_types=1);

use Contingent\Contracts\EnrollmentException;
use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../Feature/Enrollment/bootstrap.php';

it('inv95 the public activation path refuses a second active episode and cannot mutate its status directly', function (): void {
    $f = enrollmentFixture();
    $result = activateEnrollmentFixture($f);
    expect(fn () => activateEnrollmentFixture($f))->toThrow(EnrollmentException::class, 'active-school-enrollment-exists');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($result): void {
        expect(fn () => SchoolEnrollment::query()->whereKey($result->enrollmentId)->update(['status' => 'academic_leave']))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
        expect(SchoolEnrollment::query()->findOrFail($result->enrollmentId)->status->value)->toBe('active');
    });
});
