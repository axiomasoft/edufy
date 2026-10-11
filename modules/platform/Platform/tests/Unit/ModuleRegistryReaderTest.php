<?php

declare(strict_types=1);

use Platform\Application\Registry\ModuleRegistryReader;

it('loads the platform service catalog and rejects a malformed document', function (): void {
    $reader = ModuleRegistryReader::fromProjectMap();

    expect($reader->moduleNames())->toContain('Platform')
        ->and($reader->ownerOfTable('set_definitions'))->toBe('Platform');

    expect(fn () => ModuleRegistryReader::fromJson('{"schema_version":2,"catalog_version":1,"modules":[]}'))
        ->toThrow(InvalidArgumentException::class);
});
