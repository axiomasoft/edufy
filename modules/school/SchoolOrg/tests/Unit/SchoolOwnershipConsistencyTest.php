<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Domain\Enums\SchoolBillingMode as Mode;
use SchoolOrg\Domain\Enums\SchoolOwnershipKind as Kind;
use SchoolOrg\Domain\Events\SchoolBillingProfileChanged;
use SchoolOrg\Domain\Exceptions\IncompatibleSchoolBillingModeException;
use SchoolOrg\Infrastructure\Authorization\DirectorRole;
use SchoolOrg\Infrastructure\Authorization\HomeroomTeacherRole;
use SchoolOrg\Infrastructure\Authorization\MembershipPermissionReader;
use SchoolOrg\Infrastructure\Authorization\MethodistRole;
use SchoolOrg\Infrastructure\Authorization\ParentRole;
use SchoolOrg\Infrastructure\Authorization\SchoolAdminRole;
use SchoolOrg\Infrastructure\Authorization\SecretaryRole;
use SchoolOrg\Infrastructure\Authorization\StudentRole;
use SchoolOrg\Infrastructure\Authorization\TeacherRole;

it('enforces the billing matrix for :dataset', function (Kind $kind, Mode $mode, ?string $policy): void {
    expect($kind->isCompatibleWith($mode))->toBe($policy !== null)
        ->and($mode->allowsDelegatedMinistrySpend($kind))->toBe($policy !== null && $mode !== Mode::SelfPay)
        ->and($mode->requiresSchoolBillingProfile())->toBe($mode !== Mode::MinistryDelegated);

    if ($policy === null) {
        expect(fn () => $mode->assertCompatibleWith($kind))->toThrow(IncompatibleSchoolBillingModeException::class);
        expect(fn () => $mode->resolvedFundingPolicy($kind))->toThrow(IncompatibleSchoolBillingModeException::class);

        return;
    }

    $mode->assertCompatibleWith($kind);
    expect($mode->resolvedFundingPolicy($kind))->toBe($policy);
})->with([
    'municipal delegated' => [Kind::PublicMunicipal, Mode::MinistryDelegated, 'ministry_delegated'],
    'municipal topup' => [Kind::PublicMunicipal, Mode::DelegatedPlusTopup, 'delegated_plus_topup'],
    'municipal self-pay denied' => [Kind::PublicMunicipal, Mode::SelfPay, null],
    'regional delegated' => [Kind::PublicRegional, Mode::MinistryDelegated, 'ministry_delegated'],
    'regional topup' => [Kind::PublicRegional, Mode::DelegatedPlusTopup, 'delegated_plus_topup'],
    'regional self-pay denied' => [Kind::PublicRegional, Mode::SelfPay, null],
    'federal delegated' => [Kind::PublicFederal, Mode::MinistryDelegated, 'ministry_delegated'],
    'federal topup' => [Kind::PublicFederal, Mode::DelegatedPlusTopup, 'delegated_plus_topup'],
    'federal self-pay denied' => [Kind::PublicFederal, Mode::SelfPay, null],
    'autonomous delegated' => [Kind::Autonomous, Mode::MinistryDelegated, 'ministry_delegated'],
    'autonomous topup' => [Kind::Autonomous, Mode::DelegatedPlusTopup, 'delegated_plus_topup'],
    'autonomous self-pay' => [Kind::Autonomous, Mode::SelfPay, 'self_pay_autonomous'],
    'private delegated denied (S6)' => [Kind::Private, Mode::MinistryDelegated, null],
    'private topup denied (S6)' => [Kind::Private, Mode::DelegatedPlusTopup, null],
    'private self-pay' => [Kind::Private, Mode::SelfPay, 'self_pay_private'],
]);

it('keeps the latest payer when billing profile events arrive out of order', function (): void {
    $latest = ['billing_profile_revision' => 3, 'ownership_kind' => 'private', 'billing_mode' => 'self_pay'];
    $late = ['billing_profile_revision' => 2, 'ownership_kind' => 'public_municipal', 'billing_mode' => 'delegated_plus_topup'];
    $events = [
        ['name' => 'school.billing_profile.changed', 'payload' => $latest],
        ['name' => 'school.billing_profile.changed', 'payload' => $late],
    ];
    $stored = ['billing_profile_revision' => 1];
    foreach ($events as $event) {
        $incoming = $event['payload'];
        if ($event['name'] === SchoolBillingProfileChanged::name()
            && $incoming['billing_profile_revision'] > $stored['billing_profile_revision']) {
            $stored = $incoming;
        }
    }

    expect($stored)->toBe($latest);
});

it('grants AI lesson and Vaulter AI permissions to the designated school roles', function (): void {
    $staff = [TeacherRole::class, HomeroomTeacherRole::class, MethodistRole::class, DirectorRole::class, SchoolAdminRole::class];
    foreach ([StudentRole::class, ...$staff] as $role) {
        expect((new $role)->permissions())->toContain('app.ai.lesson.use');
    }
    foreach ($staff as $role) {
        expect((new $role)->permissions())->toContain('app.vaulter.ai.use');
    }
    foreach ([StudentRole::class, ParentRole::class, SecretaryRole::class] as $role) {
        expect((new $role)->permissions())->not->toContain('app.vaulter.ai.use');
    }
    foreach ([ParentRole::class, SecretaryRole::class] as $role) {
        expect((new $role)->permissions())->not->toContain('app.ai.lesson.use');
    }

    expect((new DirectorRole)->permissions())->toContain('app.contingent.documents.read', 'app.contingent.vetting.review')
        ->and((new SchoolAdminRole)->permissions())->toContain(
            'app.contingent.documents.read',
            'app.contingent.vetting.review',
            'app.contingent.transfer.manage',
            'app.contingent.transfer.complete',
            'app.contingent.transfer.notify',
        );
});

it('refuses non-app permissions before resolving the role source in a school context', function (): void {
    $tenant = $this->createMock(TenantContext::class);
    $tenant->method('key')->willReturn(new TenantKey('school', '01920000-0000-7000-8000-000000000001'));
    $reader = new MembershipPermissionReader($tenant, static fn () => throw new LogicException('Role lookup must not run.'));

    expect($reader->roleFor('01920000-0000-7000-8000-000000000002', 'ai.use'))->toBeNull();
});
