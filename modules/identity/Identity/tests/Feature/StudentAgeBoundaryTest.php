<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Identity\Contracts\AgeBand;
use Identity\Contracts\StudentAgeReader;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('evaluates age on the current UTC date including the birthday boundary', function (string $birthDate, int $expected): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-28 12:00:00', 'UTC'));
    $user = User::factory()->create(['birth_date' => $birthDate]);

    expect(app(StudentAgeReader::class)->ageYears(userId: $user->id))->toBe($expected);
})->with(['birthday today' => ['2008-09-28', 18], 'birthday tomorrow' => ['2008-09-29', 17]]);

it('fails closed when the birth date is unknown or in the future', function (?string $birthDate): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-28 12:00:00', 'UTC'));
    $user = User::factory()->create(['birth_date' => $birthDate]);
    $reader = app(StudentAgeReader::class);

    expect($reader->ageYears(userId: $user->id))->toBeNull()
        ->and($reader->ageBand(userId: $user->id))->toBe(AgeBand::Unknown)
        ->and($reader->isMinor(studentId: $user->id))->toBeNull();
})->with(['unknown' => [null], 'future' => ['2027-09-28']]);
