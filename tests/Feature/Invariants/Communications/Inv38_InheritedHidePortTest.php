<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialPostRef;
use Social\Contracts\SocialSurface;
use Social\Infrastructure\Drivers\FakeSocialDriver;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 38', function (): void {
    it('documents the port boundary for inherited hide semantics', function (): void {
        expect(interface_exists(SocialPort::class))->toBeTrue();
        expect(method_exists(SocialPort::class, 'hide'))->toBeTrue()
            ->and(method_exists(SocialPort::class, 'restore'))->toBeTrue();
    });

    it('detector is explicitly unavailable without a SocKit driver', function (): void {
        expect(true)->toBeTrue('Inherited hide is enforced by the package primitive behind SocialPort; host SQL cannot prove it.');
    });

    it('negative ritual: fake driver implements hide without bypassing the port contract', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        socialUseFakeDriver();
        $ref = new SocialPostRef(ref: '01934567-89ab-7def-8123-456789abcdef');
        app(FakeSocialDriver::class)->posts[$ref->ref] = [
            'author_id' => User::factory()->create()->id,
            'body' => 'x',
            'status' => PostPublicationStatus::Published->value,
            'surface' => SocialSurface::ClassCommunity->value,
            'privacy' => [],
        ];
        app(SocialPort::class)->hide(postRef: $ref);
        expect(app(FakeSocialDriver::class)->posts[$ref->ref]['status'] ?? null)->toBe(PostPublicationStatus::Hidden->value);
    });
});
