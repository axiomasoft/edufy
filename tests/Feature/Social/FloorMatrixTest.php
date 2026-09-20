<?php

declare(strict_types=1);

use Social\Application\Privacy\FloorMatrix;
use Social\Contracts\SocialSurface;

require_once __DIR__.'/support.php';

describe('Social floor matrix', function (): void {
    it('matches the six platform surfaces from spec section 3.2', function (string $surfaceKey, array $allowed, string $default, string $max, string $minorMax, string $minorDefault, array $contourLevels): void {
        socialUseFakeDriver();
        $floor = app(FloorMatrix::class)->platformFloor(surface: SocialSurface::from($surfaceKey));

        expect($floor->allowedScopes)->toBe($allowed)
            ->and($floor->defaultScope->value)->toBe($default)
            ->and($floor->maxScope->value)->toBe($max)
            ->and($floor->minorMaxScope->value)->toBe($minorMax)
            ->and($floor->minorDefaultScope->value)->toBe($minorDefault)
            ->and($floor->contourLevels)->toBe($contourLevels);
    })->with([
        'tenant default' => ['tenant_default', ['contour', 'group', 'direct'], 'contour', 'contour', 'contour', 'contour', ['class', 'school']],
        'class community' => ['class_community', ['contour', 'direct'], 'contour', 'contour', 'contour', 'contour', ['class']],
        'school community' => ['school_community', ['contour', 'direct'], 'contour', 'contour', 'contour', 'contour', ['school']],
        'club' => ['club', ['group', 'direct'], 'group', 'group', 'group', 'group', []],
        'subject' => ['subject', ['group', 'direct'], 'group', 'group', 'group', 'group', []],
        'school public' => ['school_public', ['public'], 'public', 'public', 'direct', 'direct', []],
        'platform announcements' => ['platform_announcements', ['platform', 'public'], 'platform', 'public', 'direct', 'direct', []],
    ]);

    it('rejects a school floor softer than the platform minimum', function (): void {
        socialUseFakeDriver();

        expect(fn () => app(FloorMatrix::class)->schoolFloor(
            surface: SocialSurface::ClassCommunity,
            schoolFloorConfig: [
                'allowed_scopes' => ['contour', 'group', 'direct'],
                'default_scope' => 'contour',
                'max_scope' => 'group',
                'minor_max_scope' => 'contour',
                'minor_default_scope' => 'contour',
                'contour_levels' => ['class'],
            ],
        ))->toThrow(InvalidArgumentException::class);
    });
});
