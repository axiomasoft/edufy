<?php

use Illuminate\Support\Facades\File;

it('keeps app limited to the bootstrap entrypoints', function (): void {
    $classes = collect(File::allFiles(app_path()))
        ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
        ->sort()
        ->values();

    expect($classes->all())->toBe([
        'Console/Commands/BootstrapCommand.php',
        'Providers/AppServiceProvider.php',
    ]);
});
