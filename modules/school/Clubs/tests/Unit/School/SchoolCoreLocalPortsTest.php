<?php

declare(strict_types=1);

use Clubs\Application\Ports\School\SchoolMembershipReader;
use Clubs\Application\Ports\School\SchoolPermissionReader;
use Clubs\Infrastructure\Composition\SchoolAdmission;
use Clubs\Infrastructure\Composition\SchoolOperations;
use Clubs\Infrastructure\School\LocalSchoolMembershipReader;
use Clubs\Infrastructure\School\LocalSchoolPermissionReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(ServiceTestCase::class);

const CLUBS_CORE_SCHOOL = '01920000-0000-7000-8000-0000000009e1';
const CLUBS_CORE_OTHER_SCHOOL = '01920000-0000-7000-8000-0000000009e2';

beforeEach(function (): void {
    Http::fake();
    Http::preventStrayRequests();
    $this->sql = [];
    DB::connection()->beforeExecuting(function (string $query): never {
        $this->sql[] = $query;
        throw new RuntimeException('School core refusal must happen before IO.');
    });
});

afterEach(function (): void {
    Http::assertNothingSent();
    expect($this->sql)->toBe([]);
});

it('resolves local school core adapters and preserves the real owner tenant guard', function (?string $school): void {
    $membership = app(SchoolMembershipReader::class);
    $permissions = app(SchoolPermissionReader::class);
    expect($membership)->toBeInstanceOf(LocalSchoolMembershipReader::class)
        ->and($permissions)->toBeInstanceOf(LocalSchoolPermissionReader::class);
    $key = $school === null ? TenantKey::platform() : new TenantKey('school', $school);

    expect(fn () => app(TenantContext::class)->runFor($key, fn () => $membership->inSchool('actor', CLUBS_CORE_SCHOOL)))
        ->toThrow(LogicException::class);
})->with([CLUBS_CORE_OTHER_SCHOOL, null]);

it('keeps actual school permission owner refusals without a self HTTP request', function (): void {
    $reader = app(SchoolPermissionReader::class);
    $tenant = app(TenantContext::class);
    $tenant->runFor(TenantKey::platform(), function () use ($reader): void {
        expect($reader->roleFor('actor', 'app.clubs.vetting.review'))->toBeNull()
            ->and($reader->actorIdsFor('app.clubs.vetting.review'))->toBe([]);
    });
    $tenant->runFor(new TenantKey('school', CLUBS_CORE_SCHOOL), function () use ($reader): void {
        expect($reader->roleFor('actor', 'clubs.vetting.review'))->toBeNull()
            ->and($reader->actorIdsFor('clubs.vetting.review'))->toBe([]);
    });
});

it('preserves available branches and refuses pending targets after renaming the school composition helpers', function (): void {
    $capabilities = ServiceCatalog::read('capabilities.json')['capabilities'];
    $pending = SchoolOperations::pending();
    expect($pending)->not->toBeEmpty();
    $refused = [];
    foreach ($pending as $target => $capability) {
        if ($capabilities[$capability]['available'] === true) {
            expect(SchoolAdmission::require($capability))->toBeNull();

            continue;
        }
        $refused[] = $capability;
        foreach ([fn () => SchoolAdmission::require($capability), fn () => app($target)] as $attempt) {
            $caught = null;
            try {
                $attempt();
            } catch (CapabilityUnavailable $failure) {
                $caught = $failure;
            }
            expect($caught)->toBeInstanceOf(CapabilityUnavailable::class)
                ->and($caught->operation)->toBe($capability)
                ->and($caught->owner)->toBe('school')
                ->and($caught->reason)->toBe($capabilities[$capability]['reason']);
        }
    }
    expect(array_values(array_unique($refused)))->toBe(['school.vetting.execute', 'school.events.school_enrollment_closed']);
});
