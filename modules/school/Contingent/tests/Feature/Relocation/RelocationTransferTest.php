<?php

declare(strict_types=1);

use Contingent\Contracts\RelocationRouter;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\CanonicalAccount as User;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('SC-RELOCATION-001 records a route without executing the target machine', function (string $route): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture(fixture: $f, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active, $route): void {
        expect(app(RelocationRouter::class)->classify(studentId: $f['student']->id, schoolId: $f['school']->id, route: $route, actorId: $f['actor']->id))->toBe($route);
        expect(AuditLog::query()->where(column: 'action', operator: '=', value: 'relocation.classify')->firstOrFail()->payload)->toMatchArray(['category' => 'enrollment', 'route' => $route]);
        expect(StudentTransfer::query()->count())->toBe(0)
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->education_form->value)->toBe('full_time');
    });
})->with(['resolved_via_transfer', 'resolved_via_remote_form']);

it('Relocation AC-3 classifies parallel schools independently and keeps every membership field', function (): void {
    $a = enrollmentFixture();
    activateEnrollmentFixture(fixture: $a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);
    $active = activateEnrollmentFixture(fixture: $b, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), fn () => app(RelocationRouter::class)->classify(studentId: $a['student']->id, schoolId: $a['school']->id, route: 'resolved_via_transfer', actorId: $a['actor']->id));
    app(TenantContext::class)->runFor(new TenantKey('school', $b['school']->id), function () use ($b, $active): void {
        $before = SchoolEnrollment::query()->findOrFail($active->enrollmentId)->getRawOriginal();
        app(RelocationRouter::class)->classify(studentId: $b['student']->id, schoolId: $b['school']->id, route: 'resolved_via_no_action', actorId: $b['actor']->id);
        expect(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->getRawOriginal())->toBe($before);
    });
});

it('Relocation AC-4 rejects unauthorized actors and leaves only a denied audit record', function (): void {
    $f = enrollmentFixture();
    activateEnrollmentFixture($f);
    $outsider = User::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $outsider): void {
        expect(fn () => app(RelocationRouter::class)->classify(studentId: $f['student']->id, schoolId: $f['school']->id, route: 'resolved_via_transfer', actorId: $outsider->id))->toThrow(LogicException::class);
        expect(AuditLog::query()->where(column: 'action', operator: '=', value: 'relocation.classify')->count())->toBe(0)
            ->and(AuditLog::query()->where(column: 'action', operator: '=', value: 'relocation.classify.denied')->count())->toBe(1);
    });
});

it('Relocation AC-5 rejects a school with no active student episode', function (): void {
    $f = enrollmentFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f): void {
        expect(fn () => app(RelocationRouter::class)->classify(studentId: $f['student']->id, schoolId: $f['school']->id, route: 'resolved_via_transfer', actorId: $f['actor']->id))->toThrow(LogicException::class);
        expect(AuditLog::query()->where(column: 'action', operator: '=', value: 'relocation.classify')->count())->toBe(0);
    });
});
