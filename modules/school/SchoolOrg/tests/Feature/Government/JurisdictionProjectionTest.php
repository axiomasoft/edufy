<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SchoolOrg\Application\Government\ApplyJurisdictionChanged;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

/** INV-83 (C2.1): the school ministry is a revisioned eventual projection; duplicates and stale revisions are ignored. */
it('applies only a newer jurisdiction revision', function (): void {
    $school = School::factory()->create()->id;
    [$a, $b] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $apply = app(ApplyJurisdictionChanged::class);
    $state = fn (): array => School::query()->whereKey($school)->first(['ministry_id', 'ministry_revision'])->only(['ministry_id', 'ministry_revision']);

    expect($apply->handle(['school_id' => $school, 'ministry_id' => $b, 'revision' => 2]))->toBeTrue()
        ->and($apply->handle(['school_id' => $school, 'ministry_id' => $a, 'revision' => 1]))->toBeFalse()
        ->and($apply->handle(['school_id' => $school, 'ministry_id' => $b, 'revision' => 2]))->toBeFalse()
        ->and($state())->toBe(['ministry_id' => $b, 'ministry_revision' => 2]);
});
