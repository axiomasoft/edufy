<?php

declare(strict_types=1);

use Platform\Application\Scaffold\ScaffoldModule;
use Platform\Application\Scaffold\ScaffoldModuleResult;

it('exposes the scaffold types used by the platform command', function (): void {
    expect(class_exists(ScaffoldModule::class))->toBeTrue()
        ->and(class_exists(ScaffoldModuleResult::class))->toBeTrue();
});
