<?php

declare(strict_types=1);

/*
 * C3.1 Clubs owner-test helpers (global functions for Pest files). Foreign facts are canonical uuids and in-memory
 * doubles of the Clubs consumer ports (Support/owner.php); the academy schema is fresh per test and the test runs as
 * the academy runtime LOGIN so K1 canonical-reference triggers check accounts seeded by the identity owner.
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
