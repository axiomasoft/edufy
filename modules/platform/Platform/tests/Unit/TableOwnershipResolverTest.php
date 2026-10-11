<?php

declare(strict_types=1);

use Platform\Application\Registry\ModuleRegistryReader;

it('gives platform its settings tables and does not claim identity users', function (): void {
    $reader = ModuleRegistryReader::fromProjectMap();

    expect($reader->ownerOfTable('audit_log'))->toBe('Platform')
        ->and($reader->ownerOfTable('users'))->not->toBe('Platform');
});
