<?php

declare(strict_types=1);

use Billing\Contracts\Segments\VerifiedAuthorPort;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Infrastructure\Market\BillingVerifiedAuthorAdapter;

it('checks current verified standing by user id through the commerce binding', function (string $status, bool $dated, bool $expected): void {
    $profile = MktAuthorProfile::factory()->create(['status' => $status, 'verified_at' => $dated ? now() : null]);
    $port = app(VerifiedAuthorPort::class);

    expect($port)->toBeInstanceOf(BillingVerifiedAuthorAdapter::class)
        ->and($port->isVerifiedAuthorForUser($profile->user_id))->toBe($expected)
        ->and($port->isVerifiedAuthorForUser($profile->id))->toBeFalse();
})->with([
    ['verified', true, true],
    ['verified', false, false],
    ['draft', false, false],
    ['suspended', true, false],
    ['archived', true, false],
]);
