<?php

declare(strict_types=1);

use Contingent\Domain\Detectors\MissingTenantScopeDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\File;

it('Inv07 keeps transfers as the sole related-school tenancy exception', function (): void {
    $source = File::get(dirname(base_path(), 2).'/modules/school/Contingent/src/Domain/Models/StudentTransfer.php');
    $violations = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): array => app(MissingTenantScopeDetector::class)->tableNames());

    expect($source)->toContain('BelongsToRelatedTenant')
        ->and($source)->toContain('from_school_id')
        ->and($source)->toContain('to_school_id')
        ->and($violations)->toBe([]);
});
