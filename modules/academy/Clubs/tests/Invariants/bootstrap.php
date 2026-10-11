<?php

declare(strict_types=1);

use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Database\Factories\OrgRecords;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in(__DIR__);

function invariantClubSchool(): School
{
    return OrgRecords::school();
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
function clubsInvariantRunForSchool(School $school, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', clubsInvariantModelKey($school)), $operation);
}

function clubsInvariantExpectQueryException(callable $operation): void
{
    expect(fn () => DB::transaction(fn (): mixed => $operation()))->toThrow(QueryException::class);
}

function clubsInvariantModelKey(Model $model): string
{
    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('Invariant fixtures must persist UUID keys.');
    }

    return $key;
}

function invariantClubInSchool(School $school): Club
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
