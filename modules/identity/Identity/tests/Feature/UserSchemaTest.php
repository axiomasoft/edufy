<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Hash;

it('uses the Identity user model for the default auth provider', function (): void {
    expect(config(key: 'auth.providers.users.model'))->toBe(User::class);
});

it('persists an Identity user through its factory', function (): void {
    $user = User::factory()->create();

    expect($user->getKey())->toBeString()
        ->and(Hash::check(value: 'password', hashedValue: $user->password))->toBeTrue();
});
