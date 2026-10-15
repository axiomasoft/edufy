<?php

declare(strict_types=1);

use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Tests\Support\OwnerDoubles;
use Clubs\Tests\Support\OwnerRef;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/owner.php';

// Owner boundary (tests/owner-boundaries.json): fresh academy schema, academy runtime LOGIN, canonical accounts by identity.
uses()->beforeEach(function (): void {
    $this->artisan('migrate:fresh')->assertSuccessful();
    OwnerRuntimeFixture::connect();
    OwnerDoubles::bind();
})->afterEach(fn () => OwnerRuntimeFixture::restore())->in(__DIR__);

function invariantClubSchool(): OwnerRef
{
    return OwnerDoubles::current()->school();
}

function clubsAccount(): OwnerRef
{
    return OwnerDoubles::current()->account();
}

function clubsLinkParent(string $parentId, string $studentId): void
{
    OwnerDoubles::current()->linkParent($parentId, $studentId);
}

/**
 * @template T
 *
 * @param  callable(): T  $operation
 * @return T
 */
function clubsInvariantRunAsPlatform(callable $operation): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), operation: $operation);
}

/**
 * @template T
 *
 * @param  callable(): T  $operation
 * @return T
 */
function clubsInvariantRunForSchool(OwnerRef $school, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', clubsInvariantModelKey($school)), $operation);
}

function clubsInvariantExpectQueryException(callable $operation): void
{
    expect(fn () => DB::transaction(fn (): mixed => $operation()))->toThrow(QueryException::class);
}

function clubsInvariantModelKey(Model|OwnerRef $model): string
{
    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('Invariant fixtures must persist UUID keys.');
    }

    return $key;
}

function invariantClubInSchool(OwnerRef $school): Club
{
    return clubsInvariantRunForSchool($school, fn (): Club => Club::factory()->create([
        'school_id' => clubsInvariantModelKey($school),
    ]));
}

function invariantExternalClub(): Club
{
    return clubsInvariantRunAsPlatform(fn (): Club => Club::factory()->create(['school_id' => null]));
}

function invariantMembershipWriter(): ClubMembershipService
{
    return app(ClubMembershipService::class);
}

function invariantCloseMembership(ClubMember $membership, string $edge = 'club.leave', ?string $actorId = null): void
{
    app(StateMachinePort::class)->fire(
        edge: $edge,
        subjectType: 'club',
        subjectId: clubsInvariantModelKey($membership),
        actorId: $actorId,
    );
}
