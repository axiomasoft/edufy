<?php

use Illuminate\Support\Facades\File;

it('keeps app limited to the bootstrap provider', function (): void {
    $classes = collect(File::allFiles(app_path()))
        ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
        ->values();

    expect($classes->all())->toBe(['Providers/AppServiceProvider.php']);
});
