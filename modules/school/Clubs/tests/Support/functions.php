<?php

declare(strict_types=1);

/*
 * Clubs owner-test helpers (global functions for Pest files). School facts use native SchoolOrg factories and local bindings; foreign facts use
 * canonical Identity uuids and consumer doubles (Support/owner.php); the school schema is fresh per test and the test runs as
 * the school runtime LOGIN so K1 canonical-reference triggers check accounts seeded by the identity owner.
 */

use Clubs\Tests\Support\OwnerDoubles;
use Clubs\Tests\Support\OwnerRef;
use Edufy\Testing\OwnerRuntimeFixture;

require_once __DIR__.'/owner.php';

/** @param array<string, mixed> $settings platform policy snapshot values for this test */
function clubsOwnerWorld(object $test, array $settings = []): OwnerDoubles
{
    $test->artisan('migrate:fresh')->assertSuccessful();
    OwnerRuntimeFixture::connect();
    $doubles = OwnerDoubles::bind();
    $doubles->settings = $settings;

    return $doubles;
}

function clubsOwnerRestore(): void
{
    OwnerRuntimeFixture::restore();
}

function clubsSchool(array $attributes = []): OwnerRef
{
    return OwnerDoubles::current()->school($attributes['timezone'] ?? 'Europe/Moscow', $attributes['is_active'] ?? true);
}

function clubsAccount(): OwnerRef
{
    return OwnerDoubles::current()->account();
}

function clubsLinkParent(string $parentId, string $studentId): void
{
    OwnerDoubles::current()->linkParent($parentId, $studentId);
}
